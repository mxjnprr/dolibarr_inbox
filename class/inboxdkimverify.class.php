<?php
/* Copyright (C) 2026 THERSANE www.thersane.fr
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    inbox/class/inboxdkimverify.class.php
 * \ingroup inbox
 * \brief   Verification of the DKIM signatures of a mail by inbox itself (RFC 6376, RFC 8463), 1.165.0
 */

/**
 * Checks the DKIM signatures of a raw mail whose domain is one of the domains given, with the public key published in
 * the DNS of that domain.
 *
 * Used on the copy of a mail joined to a delivery report: its Authentication-Results are text written by anyone, only
 * the signature itself proves that the mail left from a server holding the key of the domain. Only the signatures of
 * our own domains are checked (one DNS question on our own domain, nothing else leaves the server).
 *
 * Result per signature:
 * - pass: the signature and the hash of the body verify;
 * - fail: the signature is false or the mail was changed after signing;
 * - unverifiable: nothing can be said (copy cut, key missing or revoked, DNS silent, algorithm not supported, l= tag).
 */
class InboxDkimVerify
{
	/** Signatures checked in one mail at most */
	const MAX_SIGNATURES = 3;

	/** @var array<string,string|null> Text of the key record per « selector._domainkey.domain », null if none */
	protected static $keyCache = array();

	/** @var callable|null Resolver of the key record (tests): function (string $name): ?string */
	protected static $resolver = null;

	/**
	 * Replace the DNS lookup (tests only: a key of test, no network)
	 *
	 * @param callable|null $resolver function (string $name): ?string, text of the TXT record or null
	 * @return void
	 */
	public static function setResolver($resolver)
	{
		self::$resolver = $resolver;
		self::$keyCache = array();
	}

	/**
	 * Check the signatures of a mail made by the domains given (or their subdomains)
	 *
	 * @param string   $raw       Raw mail
	 * @param string[] $domains   Domains whose signatures are checked
	 * @param bool     $truncated The copy is known to be cut: a hash of the body that differs is unverifiable, not fail
	 * @return array<int,array{d:string,s:string,result:string,reason:string}>
	 */
	public static function verify($raw, array $domains, $truncated = false)
	{
		$raw = str_replace(array("\r\n", "\r"), "\n", (string) $raw);
		$pos = strpos($raw, "\n\n");
		if ($pos === false) {
			$head = $raw;
			$body = '';
		} else {
			$head = substr($raw, 0, $pos + 1);
			$body = (string) substr($raw, $pos + 2);
		}
		$fields = self::fields($head);
		$out = array();
		foreach ($fields as $f) {
			if (count($out) >= self::MAX_SIGNATURES) {
				break;
			}
			if (strtolower($f['name']) !== 'dkim-signature') {
				continue;
			}
			$tags = self::tags($f['value']);
			$d = strtolower(rtrim((string) ($tags['d'] ?? ''), '.'));
			$s = (string) ($tags['s'] ?? '');
			if ($d === '' || !self::ofDomains($d, $domains)) {
				continue;
			}
			$out[] = array('d' => $d, 's' => $s) + self::check($f, $tags, $fields, $body, $truncated);
		}

		return $out;
	}

	/**
	 * Is a signing domain one of the domains given or a subdomain of one
	 *
	 * @param string   $d       Signing domain
	 * @param string[] $domains Domains
	 * @return bool
	 */
	public static function ofDomains($d, array $domains)
	{
		foreach ($domains as $own) {
			$own = strtolower(trim((string) $own));
			if ($own !== '' && ($d === $own || substr($d, -strlen('.'.$own)) === '.'.$own)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One signature
	 *
	 * @param array{name:string,value:string,raw:string} $sig       Field of the signature
	 * @param array<string,string>                       $tags      Its tags
	 * @param array<int,array{name:string,value:string,raw:string}> $fields All the fields of the head, in order
	 * @param string                                     $body      Body (LF line ends)
	 * @param bool                                       $truncated Copy cut
	 * @return array{result:string,reason:string}
	 */
	protected static function check(array $sig, array $tags, array $fields, $body, $truncated)
	{
		$no = function ($reason) {
			return array('result' => 'unverifiable', 'reason' => $reason);
		};
		if (($tags['v'] ?? '') !== '1' || !isset($tags['b'], $tags['bh'], $tags['h'], $tags['s'])) {
			return $no('malformed');
		}
		$algo = strtolower((string) ($tags['a'] ?? ''));
		if (!in_array($algo, array('rsa-sha256', 'ed25519-sha256'), true)) {
			return $no('algorithm');
		}
		// A length of body signed lets anyone add text after it: never taken as a proof
		if (isset($tags['l'])) {
			return $no('length');
		}
		$canon = explode('/', strtolower((string) ($tags['c'] ?? 'simple/simple')));
		$canonHead = $canon[0] === 'relaxed' ? 'relaxed' : 'simple';
		$canonBody = ($canon[1] ?? 'simple') === 'relaxed' ? 'relaxed' : 'simple';

		$bh = base64_decode(preg_replace('/\s+/', '', (string) $tags['bh']), true);
		if ($bh === false || !hash_equals($bh, hash('sha256', self::canonBody($body, $canonBody), true))) {
			return $truncated ? $no('truncated') : array('result' => 'fail', 'reason' => 'body');
		}

		$key = self::key((string) $tags['s'], strtolower(rtrim((string) $tags['d'], '.')));
		if ($key === null) {
			return $no('key');
		}
		$keyType = strtolower((string) ($key['k'] ?? 'rsa'));
		$pub = base64_decode(preg_replace('/\s+/', '', (string) ($key['p'] ?? '')), true);
		if ($pub === false || $pub === '') {
			// Revoked key (p= empty) or unreadable
			return $no('key');
		}
		if (($algo === 'rsa-sha256') !== ($keyType === 'rsa')) {
			return $no('key');
		}

		// Data signed: the fields named by h=, the last unused one first for a name met several times, then the
		// signature itself with b= emptied, without its line end
		$data = '';
		$used = array();
		foreach (explode(':', (string) $tags['h']) as $name) {
			$name = strtolower(trim($name));
			if ($name === '') {
				continue;
			}
			for ($i = count($fields) - 1; $i >= 0; $i--) {
				if (empty($used[$i]) && strtolower($fields[$i]['name']) === $name) {
					$used[$i] = true;
					$data .= self::canonHeader($fields[$i], $canonHead)."\r\n";
					break;
				}
			}
		}
		$empty = $sig;
		$empty['raw'] = preg_replace('/(\bb\s*=)[^;]*/', '$1', $sig['raw'], 1);
		$empty['value'] = preg_replace('/(\bb\s*=)[^;]*/', '$1', $sig['value'], 1);
		$data .= self::canonHeader($empty, $canonHead);

		$signature = base64_decode(preg_replace('/\s+/', '', (string) $tags['b']), true);
		if ($signature === false || $signature === '') {
			return array('result' => 'fail', 'reason' => 'signature');
		}
		if ($algo === 'rsa-sha256') {
			if (!function_exists('openssl_verify')) {
				return $no('openssl');
			}
			$pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($pub), 64, "\n")."-----END PUBLIC KEY-----\n";
			$ok = @openssl_verify($data, $signature, $pem, OPENSSL_ALGO_SHA256);
			if ($ok === -1 || $ok === false) {
				return $no('key');
			}
		} else {
			if (!function_exists('sodium_crypto_sign_verify_detached') || strlen($pub) !== 32 || strlen($signature) !== 64) {
				return $no('key');
			}
			// RFC 8463: Ed25519 signs the SHA-256 hash of the data
			$ok = sodium_crypto_sign_verify_detached($signature, hash('sha256', $data, true), $pub) ? 1 : 0;
		}

		return $ok === 1 ? array('result' => 'pass', 'reason' => '') : array('result' => 'fail', 'reason' => 'signature');
	}

	/**
	 * Fields of a head, in order: name, value unfolded, raw text (folding kept, without the last line end)
	 *
	 * @param string $head Head (LF line ends)
	 * @return array<int,array{name:string,value:string,raw:string}>
	 */
	protected static function fields($head)
	{
		$out = array();
		foreach (explode("\n", rtrim($head, "\n")) as $line) {
			if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t") && $out) {
				$out[count($out) - 1]['raw'] .= "\r\n".$line;
				continue;
			}
			if (preg_match('/^([!-9;-~]+)[ \t]*:/', $line, $m)) {
				$out[] = array('name' => $m[1], 'raw' => $line);
			}
			if (count($out) >= 500) {
				break;
			}
		}
		foreach ($out as $k => $f) {
			$out[$k]['value'] = substr($f['raw'], strpos($f['raw'], ':') + 1);
		}

		return $out;
	}

	/**
	 * Tags of a signature or of a key record (tag=value; ...)
	 *
	 * @param string $value Value
	 * @return array<string,string>
	 */
	public static function tags($value)
	{
		$out = array();
		foreach (explode(';', (string) $value) as $part) {
			$eq = strpos($part, '=');
			if ($eq === false) {
				continue;
			}
			$name = strtolower(trim(substr($part, 0, $eq)));
			if ($name !== '' && !isset($out[$name])) {
				$out[$name] = trim(preg_replace('/[ \t]*\r?\n[ \t]+/', ' ', substr($part, $eq + 1)));
			}
		}

		return $out;
	}

	/**
	 * @param array{name:string,value:string,raw:string} $field Field
	 * @param string                                     $canon simple or relaxed
	 * @return string Field canonicalized, without line end
	 */
	protected static function canonHeader(array $field, $canon)
	{
		if ($canon === 'simple') {
			return $field['raw'];
		}
		$value = preg_replace('/\r\n(?=[ \t])/', '', $field['value']);
		$value = trim(preg_replace('/[ \t]+/', ' ', $value));

		return strtolower(trim($field['name'])).':'.$value;
	}

	/**
	 * @param string $body  Body (LF line ends)
	 * @param string $canon simple or relaxed
	 * @return string Body canonicalized (CRLF line ends)
	 */
	public static function canonBody($body, $canon)
	{
		$lines = explode("\n", (string) $body);
		if ($canon === 'relaxed') {
			foreach ($lines as $k => $l) {
				$lines[$k] = rtrim(preg_replace('/[ \t]+/', ' ', $l), " \t");
			}
		}
		while ($lines && end($lines) === '') {
			array_pop($lines);
		}
		if (!$lines) {
			return $canon === 'relaxed' ? '' : "\r\n";
		}

		return implode("\r\n", $lines)."\r\n";
	}

	/**
	 * Key record of a selector, from the DNS (cached for the request)
	 *
	 * @param string $selector Selector
	 * @param string $domain   Domain
	 * @return array<string,string>|null Tags of the record, null if none
	 */
	protected static function key($selector, $domain)
	{
		if (!preg_match('/^[a-z0-9._-]{1,63}$/i', $selector) || !preg_match('/^[a-z0-9.-]{3,253}$/', $domain)) {
			return null;
		}
		$name = strtolower($selector).'._domainkey.'.$domain;
		if (!array_key_exists($name, self::$keyCache)) {
			$text = null;
			if (self::$resolver) {
				$text = call_user_func(self::$resolver, $name);
			} elseif (function_exists('dns_get_record')) {
				foreach ((array) @dns_get_record($name, DNS_TXT) as $r) {
					$t = isset($r['entries']) && is_array($r['entries']) ? implode('', $r['entries']) : (string) ($r['txt'] ?? '');
					if (stripos($t, 'p=') !== false) {
						$text = $t;
						break;
					}
				}
			}
			self::$keyCache[$name] = $text;
		}

		return self::$keyCache[$name] === null ? null : self::tags(self::$keyCache[$name]);
	}
}
