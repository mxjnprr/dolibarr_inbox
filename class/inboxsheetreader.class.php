<?php
/* Copyright (C) 2026 AIR MKG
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
 * \file    inbox/class/inboxsheetreader.class.php
 * \ingroup inbox
 * \brief   Beginning of a spreadsheet (xlsx, ods, xls) as rows of cells, for the preview of an attachment
 */

require_once __DIR__.'/inboxcfbreader.class.php';

/**
 * Reader of the spreadsheets received by mail, for the preview window: the first rows of each sheet, as texts. Read
 * only, values only (no formula computed, the result kept in the file is shown), no style, no picture, no chart.
 *
 * - xlsx, xlsm, xltx, xltm (Office Open XML): a zip of XML parts, read as streams;
 * - ods, ots (OpenDocument): content.xml of the zip, read as a stream, the text shown by the author is kept;
 * - xls, xlt (Excel 97-2003, BIFF8, and BIFF5 of Excel 5/95): the stream Workbook of the OLE file (InboxCfbReader).
 *
 * The file is not trusted: nothing is unpacked on disk, XML is read node by node without entities nor network,
 * every count is bounded (sheets, rows, columns, cells, text, nodes, time). The library PhpSpreadsheet of the core is
 * not used: it builds the whole workbook in memory.
 */
class InboxSheetReader
{
	const MAX_SHEETS = 30;
	const MAX_ROWS = 1000;
	const MAX_COLS = 100;
	/** Cells kept for the whole file */
	const MAX_CELLS = 60000;
	/** Characters kept per cell */
	const MAX_CELL_LENGTH = 1000;
	/** Bytes of text kept for the whole file */
	const MAX_TEXT = 4194304;
	/** XML nodes or records read for the whole file */
	const MAX_NODES = 4000000;
	const MAX_SECONDS = 8;

	const NS_TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
	const NS_TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
	const NS_OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';

	/** Number formats of Excel that are not written in the file */
	const BUILTIN_FORMATS = array(
		0 => 'General', 1 => '0', 2 => '0.00', 3 => '#,##0', 4 => '#,##0.00', 5 => '#,##0', 6 => '#,##0', 7 => '#,##0.00', 8 => '#,##0.00',
		9 => '0%', 10 => '0.00%', 11 => '0.00E+00', 12 => '# ?/?', 13 => '# ??/??', 14 => 'm/d/yyyy', 15 => 'd-mmm-yy', 16 => 'd-mmm',
		17 => 'mmm-yy', 18 => 'h:mm AM/PM', 19 => 'h:mm:ss AM/PM', 20 => 'h:mm', 21 => 'h:mm:ss', 22 => 'm/d/yyyy h:mm',
		27 => 'm/d/yyyy', 28 => 'm/d/yyyy', 29 => 'm/d/yyyy', 30 => 'm/d/yyyy', 31 => 'm/d/yyyy', 32 => 'h:mm', 33 => 'h:mm:ss',
		34 => 'h:mm', 35 => 'h:mm:ss', 36 => 'm/d/yyyy', 37 => '#,##0', 38 => '#,##0', 39 => '#,##0.00', 40 => '#,##0.00',
		41 => '#,##0', 42 => '#,##0', 43 => '#,##0.00', 44 => '#,##0.00', 45 => 'mm:ss', 46 => '[h]:mm:ss', 47 => 'mm:ss.0',
		48 => '##0.0E+0', 49 => '@', 50 => 'm/d/yyyy', 51 => 'm/d/yyyy', 52 => 'm/d/yyyy', 53 => 'm/d/yyyy', 54 => 'm/d/yyyy',
		55 => 'h:mm', 56 => 'h:mm', 57 => 'm/d/yyyy', 58 => 'm/d/yyyy',
	);

	const BIFF_ERRORS = array(0x00 => '#NULL!', 0x07 => '#DIV/0!', 0x0F => '#VALUE!', 0x17 => '#REF!', 0x1D => '#NAME?', 0x24 => '#NUM!', 0x2A => '#N/A');

	/** @var string '' or why nothing is shown: protected (password), unreadable */
	public $error = '';

	/** @var bool Something was left out (rows, columns, sheets, text) */
	public $truncated = false;

	/** @var string Decimal separator of the numbers */
	protected $decimal = '.';

	/** @var string Thousands separator of the numbers whose format asks one */
	protected $thousand = '';

	/** @var callable|null function (int $timestamp, string $kind): string, kind = day, dayhour, dayhoursec, hour, hoursec */
	protected $dateFormatter = null;

	/**
	 * Sheets being read: cells by row then column (0 based). A cell is array('v' => text, 't' => '', n or d), or
	 * array('s' => index) while its shared string is not read yet
	 *
	 * @var array<int,array{name:string,cells:array<int,array<int,array<string,mixed>>>,truncated:bool}>
	 */
	protected $sheets = array();

	/** @var int */
	protected $cells = 0;

	/** @var int */
	protected $text = 0;

	/** @var int */
	protected $nodes = 0;

	/** @var float */
	protected $started = 0.0;

	/** @var bool Dates counted from 1904 (workbooks made on old Macs) */
	protected $date1904 = false;

	/** @var array<string,array<string,mixed>> Format code => what it asks */
	protected $formatCache = array();

	/**
	 * @param array{decimal?:string,thousand?:string,date?:callable} $options Writing of the numbers and dates (default:
	 *                                                                        1234.5, 2026-11-27 13:05)
	 */
	public function __construct(array $options = array())
	{
		if (isset($options['decimal'])) {
			$this->decimal = (string) $options['decimal'];
		}
		if (isset($options['thousand'])) {
			$this->thousand = (string) $options['thousand'];
		}
		if (isset($options['date']) && is_callable($options['date'])) {
			$this->dateFormatter = $options['date'];
		}
	}

	/**
	 * Options for the language of the user: separators of Dolibarr, dates written by dol_print_date()
	 *
	 * @param Translate $langs Language of the user
	 * @return array{decimal:string,thousand:string,date:callable}
	 */
	public static function optionsOf($langs)
	{
		$decimal = ',';
		$thousand = ' ';
		if ($langs->transnoentitiesnoconv('SeparatorDecimal') !== 'SeparatorDecimal') {
			$decimal = $langs->transnoentitiesnoconv('SeparatorDecimal');
		}
		if ($langs->transnoentitiesnoconv('SeparatorThousand') !== 'SeparatorThousand') {
			$thousand = $langs->transnoentitiesnoconv('SeparatorThousand');
		}
		if ($thousand === 'None') {
			$thousand = '';
		} elseif ($thousand === 'Space') {
			$thousand = ' ';
		}

		return array('decimal' => $decimal, 'thousand' => $thousand, 'date' => function ($timestamp, $kind) use ($langs) {
			// The time of the sheet is the one typed by its author: no time zone
			return dol_print_date($timestamp, $kind === 'hoursec' ? '%H:%M:%S' : $kind, 'gmt', $langs);
		});
	}

	/**
	 * A file the reader may show, by its signature and its name (cheap: called for every attachment listed)
	 *
	 * @param string $kind Signature of the content (InboxMimeParser::kind())
	 * @param string $name File name
	 * @return bool
	 */
	public static function accepts($kind, $name)
	{
		$name = strtolower((string) $name);
		if ($kind === 'zip') {
			return (bool) preg_match('/\.(xlsx|xlsm|xltx|xltm|ods|ots)$/', $name);
		}

		// An xlsx protected by a password is an OLE file: the preview says so
		return $kind === 'ole' && (bool) preg_match('/\.(xls|xlt|xlsx|xlsm)$/', $name);
	}

	/**
	 * First rows of each sheet
	 *
	 * @param string $content Content of the file
	 * @return array{sheets:array<int,array{name:string,rows:array<int,array<int,string|array{v:string,t:string}>>,truncated:bool}>,truncated:bool}
	 *         A cell is its text, or array('v' => text, 't' => 'n' number or 'd' date). Rows and columns keep their
	 *         place in the sheet (empty rows and cells included up to the last one filled). $this->error says why
	 *         there is no sheet.
	 */
	public function read($content)
	{
		$this->error = '';
		$this->truncated = false;
		$this->sheets = array();
		$this->cells = 0;
		$this->text = 0;
		$this->nodes = 0;
		$this->started = microtime(true);
		$this->date1904 = false;
		$content = (string) $content;

		$previous = libxml_use_internal_errors(true);
		// A damaged zip makes the reading of its parts complain at each node: never a warning in the answer
		set_error_handler(function () {
			return true;
		}, E_WARNING | E_NOTICE);
		try {
			if (strpos($content, InboxCfbReader::SIGNATURE) === 0) {
				$this->readOle($content);
			} elseif (strpos($content, "PK\x03\x04") === 0 && class_exists('ZipArchive') && class_exists('XMLReader')) {
				$this->readZip($content);
			} else {
				$this->error = 'unreadable';
			}
		} catch (Throwable $e) {
			// A crafted file must never break the page: what was read so far is dropped
			$this->sheets = array();
			$this->error = 'unreadable';
		}
		restore_error_handler();
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		$out = array();
		foreach (array_keys($this->sheets) as $i) {
			$out[] = array('name' => $this->sheets[$i]['name'], 'rows' => $this->rowsOf($this->sheets[$i]['cells']), 'truncated' => $this->sheets[$i]['truncated']);
			$this->truncated = $this->truncated || $this->sheets[$i]['truncated'];
			// Given back at once: the cells are not kept twice
			$this->sheets[$i]['cells'] = array();
		}
		$this->sheets = array();
		if (!$out && $this->error === '') {
			$this->error = 'unreadable';
		}

		return array('sheets' => $out, 'truncated' => $this->truncated);
	}

	// ---------- Common ----------

	/**
	 * Cells of a sheet as rows without holes
	 *
	 * @param array<int,array<int,array<string,mixed>>> $cells Cells by row then column
	 * @return array<int,array<int,string|array{v:string,t:string}>>
	 */
	protected function rowsOf(array $cells)
	{
		$rows = array();
		if (!$cells) {
			return $rows;
		}
		$last = max(array_keys($cells));
		for ($r = 0; $r <= $last; $r++) {
			$row = array();
			if (!empty($cells[$r])) {
				$width = max(array_keys($cells[$r]));
				for ($c = 0; $c <= $width; $c++) {
					$cell = isset($cells[$r][$c]) ? $cells[$r][$c] : null;
					if ($cell === null || !isset($cell['v']) || $cell['v'] === '') {
						$row[] = '';
					} else {
						$row[] = empty($cell['t']) ? $cell['v'] : array('v' => $cell['v'], 't' => $cell['t']);
					}
				}
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * A new sheet, false when the file has too many
	 *
	 * @param string $name Name
	 * @return int|false Index of the sheet
	 */
	protected function addSheet($name)
	{
		if (count($this->sheets) >= self::MAX_SHEETS) {
			$this->truncated = true;
			return false;
		}
		$name = $this->clean($name, 100);
		$this->sheets[] = array('name' => $name !== '' ? $name : (string) (count($this->sheets) + 1), 'cells' => array(), 'truncated' => false);

		return count($this->sheets) - 1;
	}

	/**
	 * Room for a cell at this place
	 *
	 * @param int $sheet Sheet
	 * @param int $row   Row, 0 based
	 * @param int $col   Column, 0 based
	 * @return bool false: out of the part shown, the sheet is marked truncated
	 */
	protected function room($sheet, $row, $col)
	{
		if ($row < 0 || $col < 0) {
			return false;
		}
		if ($row >= self::MAX_ROWS || $col >= self::MAX_COLS || $this->cells >= self::MAX_CELLS) {
			$this->sheets[$sheet]['truncated'] = true;
			return false;
		}

		return true;
	}

	/**
	 * Keep a cell (room() said yes)
	 *
	 * @param int    $sheet Sheet
	 * @param int    $row   Row, 0 based
	 * @param int    $col   Column, 0 based
	 * @param string $value Text
	 * @param string $type  '', n (number) or d (date, time)
	 * @return void
	 */
	protected function put($sheet, $row, $col, $value, $type = '')
	{
		$value = $this->clean($value, self::MAX_CELL_LENGTH);
		if ($value === '') {
			return;
		}
		if ($this->text + strlen($value) > self::MAX_TEXT) {
			$this->sheets[$sheet]['truncated'] = true;
			return;
		}
		$this->text += strlen($value);
		if (!isset($this->sheets[$sheet]['cells'][$row][$col])) {
			$this->cells++;
		}
		$this->sheets[$sheet]['cells'][$row][$col] = array('v' => $value, 't' => $type);
	}

	/**
	 * Text of a cell: valid UTF-8, no control character but line breaks and tabs, bounded
	 *
	 * @param string $text Text
	 * @param int    $max  Characters kept
	 * @return string
	 */
	protected function clean($text, $max)
	{
		$text = (string) $text;
		if ($text === '') {
			return '';
		}
		if (!mb_check_encoding($text, 'UTF-8')) {
			$text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
		}
		$text = str_replace(array("\r\n", "\r"), "\n", $text);
		$text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
		if (mb_strlen($text, 'UTF-8') > $max) {
			$text = mb_substr($text, 0, $max, 'UTF-8').'…';
		}

		return $text;
	}

	/**
	 * One more node or record read; true when the file asked too much work
	 *
	 * @return bool
	 */
	protected function over()
	{
		$this->nodes++;
		if ($this->nodes > self::MAX_NODES || (($this->nodes & 0x3FF) === 0 && microtime(true) - $this->started > self::MAX_SECONDS)) {
			$this->truncated = true;
			return true;
		}

		return false;
	}

	/**
	 * What a number format of Excel asks, enough for a preview
	 *
	 * @param string $code Format code (« #,##0.00 », « d/m/yyyy »...)
	 * @return array{type:string,min:int,max:int,thousands:bool,seconds:bool,before:string,after:string} type = general,
	 *         number, percent, scientific, day, dayhour, hour, duration; before and after = currency or unit written
	 *         around a number
	 */
	protected function formatOf($code)
	{
		$code = (string) $code;
		if (isset($this->formatCache[$code])) {
			return $this->formatCache[$code];
		}
		$out = array('type' => 'general', 'min' => 0, 'max' => 0, 'thousands' => false, 'seconds' => false, 'before' => '', 'after' => '');
		// The first section (positive numbers), without its texts, colours, conditions, spaces of alignment
		$section = explode(';', $code)[0];
		$elapsed = (bool) preg_match('/\[(h+|m+|s+)\]/i', $section);
		$clean = strtolower((string) preg_replace('/"[^"]*"|\\\\.|_.|\*.|\[[^\]]*\]/u', '', $section));
		if ($clean === '' || strpos($clean, 'general') !== false || strpos($clean, '@') !== false) {
			if (!$elapsed) {
				return $this->formatCache[$code] = $out;
			}
		}
		$digits = (bool) preg_match('/[0#?]/', $clean);
		if ($elapsed || (preg_match('/[ydhsm]/', $clean) && (!$digits || preg_match('/s\.0/', $clean)) && !preg_match('/e[+-]/', $clean))) {
			$time = $elapsed || preg_match('/[hs]/', $clean);
			$date = preg_match('/[yd]/', $clean) || (!$time && strpos($clean, 'm') !== false);
			$out['seconds'] = strpos($clean, 's') !== false;
			$out['type'] = $date ? ($time ? 'dayhour' : 'day') : ($elapsed ? 'duration' : 'hour');
		} elseif ($digits) {
			if (preg_match('/\.([0#?]+)/', $clean, $m)) {
				$out['max'] = strlen($m[1]);
				$out['min'] = substr_count($m[1], '0');
			}
			$out['thousands'] = (bool) preg_match('/[0#?],[0#?]/', $clean);
			if (preg_match('/e[+-]/', $clean)) {
				$out['type'] = 'scientific';
			} elseif (strpos($clean, '%') !== false) {
				$out['type'] = 'percent';
			} elseif (strpos($clean, '/') !== false) {
				// A fraction: the number as it is
				$out['type'] = 'general';
			} else {
				$out['type'] = 'number';
				list($out['before'], $out['after']) = self::around($section);
			}
		}

		return $this->formatCache[$code] = $out;
	}

	/**
	 * What a number format writes before and after the digits: currency of a locale « [$€-40C] », quoted text « "kg" »,
	 * escaped character, currency sign, space
	 *
	 * @param string $section First section of the format code
	 * @return array{0:string,1:string} Before and after
	 */
	protected static function around($section)
	{
		$before = '';
		$after = '';
		$digits = false;
		if (preg_match_all('/\[\$([^\]-]*)[^\]]*\]|\[[^\]]*\]|"([^"]*)"|\\\\(.)|_.|\*.|([0#?])|(.)/su', (string) $section, $tokens, PREG_SET_ORDER)) {
			foreach ($tokens as $m) {
				if (isset($m[4]) && $m[4] !== '') {
					// Only what follows the last digit is written after the number
					$digits = true;
					$after = '';
					continue;
				}
				$text = (isset($m[1]) ? $m[1] : '').(isset($m[2]) ? $m[2] : '').(isset($m[3]) ? $m[3] : '');
				if (isset($m[5]) && preg_match('/^[€$£¥\x{20}\x{A0}\x{202F}]$/u', $m[5])) {
					$text .= $m[5];
				}
				if ($digits) {
					$after .= $text;
				} else {
					$before .= $text;
				}
			}
		}

		return array(mb_substr($before, 0, 12, 'UTF-8'), mb_substr($after, 0, 12, 'UTF-8'));
	}

	/**
	 * A number of a sheet as its format shows it
	 *
	 * @param float  $value Number
	 * @param string $code  Format code
	 * @return array{0:string,1:string} Text and type (n or d)
	 */
	protected function formatNumber($value, $code)
	{
		$value = (float) $value;
		$f = $this->formatOf($code);
		if (!is_finite($value)) {
			return array('', 'n');
		}
		switch ($f['type']) {
			case 'day':
			case 'dayhour':
			case 'hour':
			case 'duration':
				$text = $this->formatDate($value, $f['type'], $f['seconds']);
				if ($text !== null) {
					return array($text, 'd');
				}
				return array($this->general($value), 'n');
			case 'percent':
				return array($this->fixed($value * 100, $f['min'], $f['max'], $f['thousands']).'%', 'n');
			case 'number':
				return array(rtrim($f['before'].$this->fixed($value, $f['min'], $f['max'], $f['thousands']).$f['after']), 'n');
			case 'scientific':
				return array(str_replace('.', $this->decimal, sprintf('%.'.max(0, min(10, $f['max'])).'E', $value)), 'n');
		}

		return array($this->general($value), 'n');
	}

	/**
	 * A number without format: as many decimals as it has, at most 10 (the noise of the floating point is rounded)
	 *
	 * @param float $value Number
	 * @return string
	 */
	protected function general($value)
	{
		$abs = abs($value);
		if ($abs !== 0.0 && ($abs >= 1e15 || $abs < 1e-9)) {
			$text = (string) preg_replace('/\.?0+E/', 'E', sprintf('%.9E', $value));
		} elseif ($value == floor($value)) {
			$text = number_format($value, 0, '.', '');
		} else {
			$text = rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.');
		}

		return str_replace('.', $this->decimal, $text === '-0' ? '0' : $text);
	}

	/**
	 * A number with the decimals of its format
	 *
	 * @param float $value     Number
	 * @param int   $min       Decimals always shown
	 * @param int   $max       Decimals shown when they are not zero
	 * @param bool  $thousands Thousands separated
	 * @return string
	 */
	protected function fixed($value, $min, $max, $thousands)
	{
		$max = max(0, min(10, $max));
		$text = number_format($value, $max, '.', $thousands ? "\x01" : '');
		if ($max > $min && strpos($text, '.') !== false) {
			$cut = strlen($text);
			$least = strpos($text, '.') + $min + ($min > 0 ? 1 : 0);
			while ($cut > $least && ($text[$cut - 1] === '0' || $text[$cut - 1] === '.')) {
				$cut--;
				if ($text[$cut] === '.') {
					break;
				}
			}
			$text = substr($text, 0, $cut);
		}
		if (preg_match('/^-[0.\x01]*$/', $text)) {
			$text = substr($text, 1);
		}

		return str_replace(array('.', "\x01"), array($this->decimal, $this->thousand), $text);
	}

	/**
	 * A date or a time kept as a number of days
	 *
	 * @param float  $serial  Days since 1900 (or 1904), the time in the decimals
	 * @param string $kind    day, dayhour, hour, duration
	 * @param bool   $seconds Seconds shown
	 * @return string|null null: not a date the calendar knows
	 */
	protected function formatDate($serial, $kind, $seconds)
	{
		if ($serial < 0 || $serial >= 2958466) {
			return null;
		}
		if ($kind === 'duration' || ($kind === 'hour' && $serial >= 1)) {
			$total = (int) round($serial * 86400);
			return sprintf($seconds ? '%d:%02d:%02d' : '%d:%02d', intdiv($total, 3600), intdiv($total % 3600, 60), $total % 60);
		}
		if ($this->date1904) {
			$timestamp = (int) round(($serial - 24107) * 86400);
		} else {
			// Excel counts a 29 February 1900 that never was: the days before it are one day late
			$timestamp = (int) round(($serial - ($serial < 61 ? 25568 : 25569)) * 86400);
		}
		if ($kind === 'hour') {
			$timestamp = (int) round(($serial - floor($serial)) * 86400);
		} elseif ($kind === 'dayhour' && $serial < 1) {
			// A time alone in a column of dates and times
			$kind = 'hour';
			$timestamp = (int) round($serial * 86400);
		}
		$kind = $kind === 'day' ? 'day' : ($kind === 'hour' ? ($seconds ? 'hoursec' : 'hour') : ($seconds ? 'dayhoursec' : 'dayhour'));
		if ($this->dateFormatter !== null) {
			return (string) call_user_func($this->dateFormatter, $timestamp, $kind);
		}
		$formats = array('day' => 'Y-m-d', 'dayhour' => 'Y-m-d H:i', 'dayhoursec' => 'Y-m-d H:i:s', 'hour' => 'H:i', 'hoursec' => 'H:i:s');

		return gmdate($formats[$kind], $timestamp);
	}

	// ---------- Zip: xlsx and ods ----------

	/**
	 * @param string $content Content of the file
	 * @return void
	 */
	protected function readZip($content)
	{
		$tmp = tempnam(sys_get_temp_dir(), 'ibxs');
		if ($tmp === false) {
			$this->error = 'unreadable';
			return;
		}
		$zip = new ZipArchive();
		try {
			if (file_put_contents($tmp, $content) === false || $zip->open($tmp) !== true) {
				$this->error = 'unreadable';
				return;
			}
			if ($zip->locateName('content.xml') !== false && $zip->locateName('xl/workbook.xml') === false) {
				$manifest = $zip->locateName('META-INF/manifest.xml') !== false ? (string) $this->part($zip, 'META-INF/manifest.xml', 1048576) : '';
				if (strpos($manifest, 'encryption-data') !== false) {
					$this->error = 'protected';
				} else {
					$this->readOds($tmp);
				}
			} else {
				$this->readXlsx($zip, $tmp);
			}
		} finally {
			@$zip->close();
			@unlink($tmp);
		}
	}

	/**
	 * A small part of the zip, in memory
	 *
	 * @param ZipArchive $zip  Zip
	 * @param string     $name Entry
	 * @param int        $max  Bytes read at most
	 * @return string|null null when the entry is missing
	 */
	protected function part(ZipArchive $zip, $name, $max)
	{
		$stream = $zip->getStream($name);
		if (!$stream) {
			return null;
		}
		$data = '';
		while (!feof($stream) && strlen($data) < $max) {
			$chunk = fread($stream, min(65536, $max - strlen($data)));
			if ($chunk === false || $chunk === '') {
				break;
			}
			$data .= $chunk;
		}
		fclose($stream);

		return $data;
	}

	/**
	 * XML reader on a part of the zip, read as a stream: never the whole part in memory, no entity, no network
	 *
	 * @param string $tmp  File of the zip
	 * @param string $name Entry
	 * @return XMLReader|null
	 */
	protected function xml($tmp, $name)
	{
		$xml = new XMLReader();
		// Before PHP 8, a page that turned the loading of entities off also forbids opening a file: allowed for this call
		// only (entities are never expanded here, with or without it)
		$off = PHP_VERSION_ID < 80000 && function_exists('libxml_disable_entity_loader') && libxml_disable_entity_loader(false);
		$opened = @$xml->open('zip://'.$tmp.'#'.$name, null, LIBXML_NONET | LIBXML_COMPACT);
		if ($off) {
			libxml_disable_entity_loader(true);
		}

		return $opened ? $xml : null;
	}

	/**
	 * Path of a part named by a relation
	 *
	 * @param string $base   Folder of the part that holds the relation (« xl »)
	 * @param string $target Target of the relation
	 * @return string
	 */
	protected static function partPath($base, $target)
	{
		$target = (string) $target;
		$path = strpos($target, '/') === 0 ? substr($target, 1) : ($base !== '' ? $base.'/' : '').$target;
		$out = array();
		foreach (explode('/', $path) as $piece) {
			if ($piece === '..') {
				array_pop($out);
			} elseif ($piece !== '' && $piece !== '.') {
				$out[] = $piece;
			}
		}

		return implode('/', $out);
	}

	/**
	 * Office Open XML workbook
	 *
	 * @param ZipArchive $zip Zip
	 * @param string     $tmp File of the zip
	 * @return void
	 */
	protected function readXlsx(ZipArchive $zip, $tmp)
	{
		// Where the workbook is
		$workbook = 'xl/workbook.xml';
		$xml = $zip->locateName('_rels/.rels') !== false ? $this->xml($tmp, '_rels/.rels') : null;
		if ($xml) {
			while (@$xml->read() && !$this->over()) {
				if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'Relationship' && preg_match('~/officeDocument$~', (string) $xml->getAttribute('Type'))) {
					$workbook = self::partPath('', (string) $xml->getAttribute('Target'));
					break;
				}
			}
			$xml->close();
		}
		if ($zip->locateName($workbook) === false) {
			$this->error = 'unreadable';
			return;
		}
		$base = strpos($workbook, '/') !== false ? substr($workbook, 0, strrpos($workbook, '/')) : '';

		// Its sheets, in the order of the tabs
		$declared = array();
		$xml = $this->xml($tmp, $workbook);
		while ($xml && @$xml->read() && !$this->over()) {
			if ($xml->nodeType !== XMLReader::ELEMENT) {
				continue;
			}
			if ($xml->localName === 'workbookPr') {
				$this->date1904 = in_array((string) $xml->getAttribute('date1904'), array('1', 'true'), true);
			} elseif ($xml->localName === 'sheet' && count($declared) < 500) {
				$rid = '';
				// The relation id is in the namespace of the relations, whatever its prefix
				if ($xml->moveToFirstAttribute()) {
					do {
						if ($xml->localName === 'id' && $xml->prefix !== '') {
							$rid = $xml->value;
						}
					} while ($xml->moveToNextAttribute());
					$xml->moveToElement();
				}
				$declared[] = array('name' => (string) $xml->getAttribute('name'), 'rid' => $rid);
			}
		}
		if ($xml) {
			$xml->close();
		}

		// The parts they are in
		$targets = array();
		$shared = '';
		$styles = '';
		$rels = ($base !== '' ? $base.'/' : '').'_rels/'.basename($workbook).'.rels';
		$xml = $zip->locateName($rels) !== false ? $this->xml($tmp, $rels) : null;
		while ($xml && @$xml->read() && !$this->over()) {
			if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'Relationship') {
				$type = (string) $xml->getAttribute('Type');
				$path = self::partPath($base, (string) $xml->getAttribute('Target'));
				$targets[(string) $xml->getAttribute('Id')] = $path;
				if (preg_match('~/sharedStrings$~', $type)) {
					$shared = $path;
				} elseif (preg_match('~/styles$~', $type)) {
					$styles = $path;
				}
			}
		}
		if ($xml) {
			$xml->close();
		}

		$formats = $styles !== '' && $zip->locateName($styles) !== false ? $this->xlsxFormats($tmp, $styles) : array();

		$wanted = array();
		foreach ($declared as $d) {
			if (!isset($targets[$d['rid']]) || $zip->locateName($targets[$d['rid']]) === false || !preg_match('~worksheets/~', $targets[$d['rid']])) {
				// A chart sheet, a macro sheet, a missing part
				continue;
			}
			$index = $this->addSheet($d['name']);
			if ($index === false) {
				break;
			}
			$this->xlsxSheet($tmp, $targets[$d['rid']], $index, $formats, $wanted);
		}
		if ($wanted) {
			$strings = $shared !== '' && $zip->locateName($shared) !== false ? $this->xlsxStrings($tmp, $shared, $wanted) : array();
			$this->resolveStrings($strings);
		}
	}

	/**
	 * The cells waiting for a shared string get their text
	 *
	 * @param array<int,string> $strings Index => text
	 * @return void
	 */
	protected function resolveStrings(array $strings)
	{
		foreach ($this->sheets as $s => $sheet) {
			foreach ($sheet['cells'] as $r => $row) {
				foreach ($row as $c => $cell) {
					if (!isset($cell['s'])) {
						continue;
					}
					unset($this->sheets[$s]['cells'][$r][$c]);
					$this->cells--;
					if (isset($strings[$cell['s']])) {
						$this->put($s, $r, $c, $strings[$cell['s']]);
					}
				}
			}
		}
	}

	/**
	 * Number format of each cell style of a workbook
	 *
	 * @param string $tmp  File of the zip
	 * @param string $name Part of the styles
	 * @return array<int,string> Style index => format code
	 */
	protected function xlsxFormats($tmp, $name)
	{
		$custom = array();
		$out = array();
		$inCellXfs = false;
		$xml = $this->xml($tmp, $name);
		while ($xml && @$xml->read() && !$this->over()) {
			if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'cellXfs') {
				break;
			}
			if ($xml->nodeType !== XMLReader::ELEMENT) {
				continue;
			}
			if ($xml->localName === 'numFmt' && count($custom) < 5000) {
				$custom[(int) $xml->getAttribute('numFmtId')] = (string) $xml->getAttribute('formatCode');
			} elseif ($xml->localName === 'cellXfs') {
				$inCellXfs = true;
			} elseif ($inCellXfs && $xml->localName === 'xf' && count($out) < 65536) {
				$id = (int) $xml->getAttribute('numFmtId');
				$out[] = isset($custom[$id]) ? $custom[$id] : (isset(self::BUILTIN_FORMATS[$id]) ? self::BUILTIN_FORMATS[$id] : 'General');
			}
		}
		if ($xml) {
			$xml->close();
		}

		return $out;
	}

	/**
	 * One sheet of a workbook
	 *
	 * @param string            $tmp     File of the zip
	 * @param string            $name    Part of the sheet
	 * @param int               $sheet   Index of the sheet
	 * @param array<int,string> $formats Style index => format code
	 * @param array<int,bool>   $wanted  Shared strings to read, completed
	 * @return void
	 */
	protected function xlsxSheet($tmp, $name, $sheet, array $formats, array &$wanted)
	{
		$xml = $this->xml($tmp, $name);
		if (!$xml) {
			return;
		}
		$row = -1;
		$col = -1;
		$more = @$xml->read();
		while ($more && !$this->over()) {
			if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'sheetData') {
				break;
			}
			if ($xml->nodeType !== XMLReader::ELEMENT) {
				$more = @$xml->read();
				continue;
			}
			if ($xml->localName === 'row') {
				$r = (int) $xml->getAttribute('r');
				$row = $r > 0 ? $r - 1 : $row + 1;
				$col = -1;
				if ($row >= self::MAX_ROWS) {
					// Rows come in order: the rest of the sheet is not shown
					$this->sheets[$sheet]['truncated'] = true;
					break;
				}
			} elseif ($xml->localName === 'c') {
				$ref = (string) $xml->getAttribute('r');
				$col = preg_match('/^([A-Za-z]{1,3})/', $ref, $m) ? self::columnIndex($m[1]) : $col + 1;
				$type = (string) $xml->getAttribute('t');
				$style = (int) $xml->getAttribute('s');
				$value = null;
				if (!$xml->isEmptyElement) {
					$depth = $xml->depth;
					$inline = '';
					// Its value <v>, or the text typed in the cell <is><t>; never the phonetic guide <rPh>
					$more = @$xml->read();
					while ($more && !($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) && !$this->over()) {
						if ($xml->nodeType === XMLReader::ELEMENT) {
							if ($xml->localName === 'rPh' || $xml->localName === 'f') {
								$more = @$xml->next();
								continue;
							}
							if ($xml->localName === 'v') {
								$value = $xml->readString();
							} elseif ($xml->localName === 't') {
								$inline .= $xml->readString();
							}
						}
						$more = @$xml->read();
					}
					if ($value === null && $inline !== '') {
						$value = $inline;
						$type = 'inlineStr';
					}
				}
				if ($value !== null && $value !== '' && $row >= 0 && $this->room($sheet, $row, $col)) {
					$this->xlsxCell($sheet, $row, $col, $type, $value, isset($formats[$style]) ? $formats[$style] : 'General', $wanted);
				}
			}
			$more = @$xml->read();
		}
		$xml->close();
	}

	/**
	 * @param int             $sheet  Sheet
	 * @param int             $row    Row
	 * @param int             $col    Column
	 * @param string          $type   Type of the cell (attribute t)
	 * @param string          $value  Value
	 * @param string          $format Format code of its style
	 * @param array<int,bool> $wanted Shared strings to read, completed
	 * @return void
	 */
	protected function xlsxCell($sheet, $row, $col, $type, $value, $format, array &$wanted)
	{
		switch ($type) {
			case 's':
				if (ctype_digit($value)) {
					$wanted[(int) $value] = true;
					if (!isset($this->sheets[$sheet]['cells'][$row][$col])) {
						$this->cells++;
					}
					$this->sheets[$sheet]['cells'][$row][$col] = array('s' => (int) $value);
				}
				return;
			case 'b':
				$this->put($sheet, $row, $col, $value === '1' ? 'TRUE' : 'FALSE');
				return;
			case 'd':
				$this->put($sheet, $row, $col, str_replace('T', ' ', (string) preg_replace('/(\.\d+)?Z?$/', '', $value)), 'd');
				return;
			case 'str':
			case 'inlineStr':
			case 'e':
				$this->put($sheet, $row, $col, self::unescape($value));
				return;
		}
		if (is_numeric($value)) {
			$f = $this->formatNumber((float) $value, $format);
			$this->put($sheet, $row, $col, $f[0], $f[1]);
		} else {
			$this->put($sheet, $row, $col, $value);
		}
	}

	/**
	 * Shared strings of a workbook, only the ones the cells shown use
	 *
	 * @param string          $tmp    File of the zip
	 * @param string          $name   Part of the shared strings
	 * @param array<int,bool> $wanted Indexes to read
	 * @return array<int,string>
	 */
	protected function xlsxStrings($tmp, $name, array $wanted)
	{
		$out = array();
		$last = max(array_keys($wanted));
		$index = -1;
		$xml = $this->xml($tmp, $name);
		$more = $xml ? @$xml->read() : false;
		while ($more && !$this->over()) {
			if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'si') {
				$more = @$xml->read();
				continue;
			}
			$index++;
			if ($index > $last) {
				break;
			}
			if (!isset($wanted[$index]) || $xml->isEmptyElement) {
				$more = @$xml->next();
				continue;
			}
			$depth = $xml->depth;
			$text = '';
			$more = @$xml->read();
			while ($more && !($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) && !$this->over()) {
				if ($xml->nodeType === XMLReader::ELEMENT) {
					if ($xml->localName === 'rPh') {
						$more = @$xml->next();
						continue;
					}
					if ($xml->localName === 't' && strlen($text) < self::MAX_CELL_LENGTH * 4) {
						$text .= $xml->readString();
					}
				}
				$more = @$xml->read();
			}
			$out[$index] = self::unescape($text);
			$more = @$xml->read();
		}
		if ($xml) {
			$xml->close();
		}

		return $out;
	}

	/**
	 * Characters Excel writes as _xHHHH_ (line breaks, control characters)
	 *
	 * @param string $text Text
	 * @return string
	 */
	protected static function unescape($text)
	{
		if (strpos($text, '_x') === false) {
			return $text;
		}

		return (string) preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', function ($m) {
			$code = hexdec($m[1]);
			return $code === 0x5F ? '_' : ($code < 0xD800 || $code > 0xDFFF ? mb_convert_encoding(pack('n', $code), 'UTF-8', 'UTF-16BE') : '');
		}, $text);
	}

	/**
	 * Column of a cell reference: A = 0, Z = 25, AA = 26
	 *
	 * @param string $letters Letters
	 * @return int
	 */
	public static function columnIndex($letters)
	{
		$n = 0;
		foreach (str_split(strtoupper($letters)) as $letter) {
			$n = $n * 26 + (ord($letter) - 64);
		}

		return $n - 1;
	}

	/**
	 * OpenDocument spreadsheet
	 *
	 * @param string $tmp File of the zip
	 * @return void
	 */
	protected function readOds($tmp)
	{
		$xml = $this->xml($tmp, 'content.xml');
		if (!$xml) {
			$this->error = 'unreadable';
			return;
		}
		$sheet = false;
		$tableDepth = -1;
		$row = 0;
		$more = @$xml->read();
		while ($more && !$this->over()) {
			if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $tableDepth && $xml->localName === 'table') {
				$tableDepth = -1;
				$sheet = false;
			}
			if ($xml->nodeType !== XMLReader::ELEMENT || $xml->namespaceURI !== self::NS_TABLE) {
				$more = @$xml->read();
				continue;
			}
			if ($xml->localName === 'table') {
				if ($tableDepth >= 0 || count($this->sheets) >= self::MAX_SHEETS) {
					// A table inside a cell, or one sheet too many
					$this->truncated = $this->truncated || $tableDepth < 0;
					$more = @$xml->next();
					continue;
				}
				$sheet = $this->addSheet((string) $xml->getAttributeNs('name', self::NS_TABLE));
				$tableDepth = $xml->isEmptyElement ? -1 : $xml->depth;
				$row = 0;
			} elseif ($xml->localName === 'table-row' && $sheet !== false) {
				$repeat = max(1, (int) $xml->getAttributeNs('number-rows-repeated', self::NS_TABLE));
				$cells = $xml->isEmptyElement ? array() : $this->odsRow($xml);
				if ($cells && $row < self::MAX_ROWS) {
					// A filled row repeated: each copy shown, as far as the preview goes
					for ($i = 0; $i < $repeat && $row + $i < self::MAX_ROWS; $i++) {
						foreach ($cells as $col => $cell) {
							if ($this->room($sheet, $row + $i, $col)) {
								$this->put($sheet, $row + $i, $col, $cell[0], $cell[1]);
							}
						}
					}
				}
				if ($cells && $row + $repeat > self::MAX_ROWS) {
					$this->sheets[$sheet]['truncated'] = true;
				}
				// The empty rows that end a sheet are repeated up to its last line: they only move the count
				$row = min($row + $repeat, 2000000);
			}
			$more = @$xml->read();
		}
		$xml->close();
	}

	/**
	 * Cells of a row, the reader on its opening tag; it ends on its closing tag
	 *
	 * @param XMLReader $xml Reader
	 * @return array<int,array{0:string,1:string}> Column => text and type; the columns out of the preview are left out
	 */
	protected function odsRow(XMLReader $xml)
	{
		$out = array();
		$depth = $xml->depth;
		$col = 0;
		$more = @$xml->read();
		while ($more && !($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) && !$this->over()) {
			if ($xml->nodeType === XMLReader::ELEMENT && $xml->namespaceURI === self::NS_TABLE && ($xml->localName === 'table-cell' || $xml->localName === 'covered-table-cell')) {
				$repeat = max(1, (int) $xml->getAttributeNs('number-columns-repeated', self::NS_TABLE));
				$cell = $xml->localName === 'table-cell' ? $this->odsCell($xml) : null;
				if ($cell === null && !$xml->isEmptyElement) {
					// A cell covered by a merged one: nothing of its own to show
					$more = @$xml->next();
					$col = min($col + $repeat, 100000);
					continue;
				}
				if ($cell !== null && $cell[0] !== '') {
					for ($i = 0; $i < $repeat && $col + $i < self::MAX_COLS; $i++) {
						$out[$col + $i] = $cell;
					}
					if ($col + $repeat > self::MAX_COLS) {
						// Kept out of the row: room() marks the sheet when a cell is refused
						$out[self::MAX_COLS] = $cell;
					}
				}
				$col = min($col + $repeat, 100000);
			}
			$more = @$xml->read();
		}

		return $out;
	}

	/**
	 * Text of a cell, the reader on its opening tag; it ends on its closing tag (or stays on an empty tag)
	 *
	 * @param XMLReader $xml Reader
	 * @return array{0:string,1:string} Text and type
	 */
	protected function odsCell(XMLReader $xml)
	{
		$valueType = (string) $xml->getAttributeNs('value-type', self::NS_OFFICE);
		$type = in_array($valueType, array('float', 'percentage', 'currency'), true) ? 'n' : (in_array($valueType, array('date', 'time'), true) ? 'd' : '');
		// Kept for a cell written without its text (files made by scripts)
		$fallback = '';
		if ($valueType === 'float' || $valueType === 'currency' || $valueType === 'percentage') {
			$raw = (string) $xml->getAttributeNs('value', self::NS_OFFICE);
			$fallback = is_numeric($raw) ? ($valueType === 'percentage' ? $this->general((float) $raw * 100).'%' : $this->general((float) $raw)) : '';
		} elseif ($valueType === 'date') {
			$fallback = str_replace('T', ' ', (string) $xml->getAttributeNs('date-value', self::NS_OFFICE));
		} elseif ($valueType === 'time') {
			$fallback = preg_match('/^PT(\d+)H(\d+)M(\d+)/', (string) $xml->getAttributeNs('time-value', self::NS_OFFICE), $m) ? sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3]) : '';
		} elseif ($valueType === 'boolean') {
			$fallback = $xml->getAttributeNs('boolean-value', self::NS_OFFICE) === 'true' ? 'TRUE' : 'FALSE';
		} elseif ($valueType === 'string') {
			$fallback = (string) $xml->getAttributeNs('string-value', self::NS_OFFICE);
		}
		if ($xml->isEmptyElement) {
			return array($fallback, $type);
		}

		$depth = $xml->depth;
		$text = '';
		$paragraphs = 0;
		$inParagraph = -1;
		$more = @$xml->read();
		while ($more && !($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) && !$this->over()) {
			if ($xml->nodeType === XMLReader::ELEMENT) {
				$name = $xml->localName;
				if ($name === 'annotation' || $name === 'table' || $name === 'frame' || $name === 'shapes') {
					// The comment of a cell, a table or a picture inside it: not its text
					$more = @$xml->next();
					continue;
				}
				if ($xml->namespaceURI === self::NS_TEXT && strlen($text) < self::MAX_CELL_LENGTH * 4) {
					if (($name === 'p' || $name === 'h') && $inParagraph < 0) {
						$text .= $paragraphs++ ? "\n" : '';
						$inParagraph = $xml->isEmptyElement ? -1 : $xml->depth;
					} elseif ($name === 's') {
						$text .= str_repeat(' ', max(1, min(100, (int) $xml->getAttributeNs('c', self::NS_TEXT))));
					} elseif ($name === 'tab') {
						$text .= "\t";
					} elseif ($name === 'line-break') {
						$text .= "\n";
					}
				}
			} elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $inParagraph) {
				$inParagraph = -1;
			} elseif ($inParagraph >= 0 && in_array($xml->nodeType, array(XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::WHITESPACE), true)) {
				if (strlen($text) < self::MAX_CELL_LENGTH * 4) {
					$text .= preg_replace('/[ \t\r\n]+/', ' ', $xml->value);
				}
			}
			$more = @$xml->read();
		}

		return array($paragraphs ? $text : $fallback, $type);
	}

	// ---------- OLE: xls ----------

	/**
	 * Excel 97-2003 workbook
	 *
	 * @param string $content Content of the file
	 * @return void
	 */
	protected function readOle($content)
	{
		$cfb = new InboxCfbReader();
		if (!$cfb->load($content)) {
			$this->error = 'unreadable';
			return;
		}
		$streams = array();
		foreach ($cfb->children($cfb->root()) as $name => $index) {
			$streams[strtolower((string) $name)] = $index;
		}
		if (isset($streams['encryptedpackage'])) {
			// An xlsx with a password
			$this->error = 'protected';
			return;
		}
		$index = isset($streams['workbook']) ? $streams['workbook'] : (isset($streams['book']) ? $streams['book'] : null);
		$data = $index === null ? '' : $cfb->stream($index);
		unset($cfb);
		if (strlen($data) < 8) {
			$this->error = 'unreadable';
			return;
		}
		$this->readBiff($data);
	}

	/**
	 * Records of the workbook stream ([MS-XLS])
	 *
	 * @param string $data Stream
	 * @return void
	 */
	protected function readBiff($data)
	{
		$length = strlen($data);
		$biff8 = true;
		$codepage = 1252;
		$customFormats = array();
		$xfs = array();
		$bound = array();
		$sst = array();
		$first = true;
		$pos = 0;
		while ($pos + 4 <= $length && !$this->over()) {
			$id = InboxCfbReader::u16($data, $pos);
			$size = InboxCfbReader::u16($data, $pos + 2);
			$at = $pos + 4;
			$pos = $at + $size;
			if ($pos > $length) {
				break;
			}
			if ($first) {
				// The stream begins with the BOF of the workbook, which says the version
				if ($id !== 0x0809 || $size < 4) {
					$this->error = 'unreadable';
					return;
				}
				$version = InboxCfbReader::u16($data, $at);
				if ($version !== 0x0600 && $version !== 0x0500) {
					$this->error = 'unreadable';
					return;
				}
				$biff8 = $version === 0x0600;
				$first = false;
				continue;
			}
			switch ($id) {
				case 0x002F:	// FILEPASS: the records that follow are encrypted
					$this->error = 'protected';
					return;
				case 0x0042:	// CODEPAGE
					$codepage = $size >= 2 ? InboxCfbReader::u16($data, $at) : 1252;
					break;
				case 0x0022:	// DATEMODE
					$this->date1904 = $size >= 2 && InboxCfbReader::u16($data, $at) === 1;
					break;
				case 0x041E:	// FORMAT
					if ($size >= 5 && count($customFormats) < 5000) {
						$customFormats[InboxCfbReader::u16($data, $at)] = $biff8
							? self::biffString(substr($data, $at + 2, $size - 2), 2)
							: self::bytes(substr($data, $at + 3, ord($data[$at + 2])), $codepage);
					}
					break;
				case 0x00E0:	// XF: the number format of a cell style
					if ($size >= 4 && count($xfs) < 65536) {
						$xfs[] = InboxCfbReader::u16($data, $at + 2);
					}
					break;
				case 0x0085:	// BOUNDSHEET
					if ($size >= 8 && count($bound) < 500) {
						$name = $biff8 ? self::biffString(substr($data, $at + 6, $size - 6), 1) : self::bytes(substr($data, $at + 7, ord($data[$at + 6])), $codepage);
						$bound[] = array('offset' => InboxCfbReader::u32($data, $at), 'type' => ord($data[$at + 5]), 'name' => $name);
					}
					break;
				case 0x00FC:	// SST, continued in the CONTINUE records that follow
					$sst = array(array($at, $size));
					while ($pos + 4 <= $length && InboxCfbReader::u16($data, $pos) === 0x003C && count($sst) < 100000) {
						$more = InboxCfbReader::u16($data, $pos + 2);
						if ($pos + 4 + $more > $length) {
							break;
						}
						$sst[] = array($pos + 4, $more);
						$pos += 4 + $more;
					}
					break;
				case 0x000A:	// EOF of the workbook globals
					break 2;
			}
		}

		$formats = array();
		foreach ($xfs as $i => $formatIndex) {
			$formats[$i] = isset($customFormats[$formatIndex]) ? $customFormats[$formatIndex] : (isset(self::BUILTIN_FORMATS[$formatIndex]) ? self::BUILTIN_FORMATS[$formatIndex] : 'General');
		}

		$wanted = array();
		foreach ($bound as $b) {
			if ($b['type'] !== 0 || $b['offset'] <= 0 || $b['offset'] + 4 > $length) {
				// A chart, a macro sheet
				continue;
			}
			$index = $this->addSheet($b['name']);
			if ($index === false) {
				break;
			}
			$this->biffSheet($data, $b['offset'], $index, $biff8, $codepage, $formats, $wanted);
		}
		if ($wanted) {
			$this->resolveStrings($sst ? $this->biffStrings($data, $sst, $wanted) : array());
		}
	}

	/**
	 * Cells of one sheet
	 *
	 * @param string            $data     Stream
	 * @param int               $pos      Place of the BOF of the sheet
	 * @param int               $sheet    Index of the sheet
	 * @param bool              $biff8    Excel 97 and later
	 * @param int               $codepage Code page of the texts before Excel 97
	 * @param array<int,string> $formats  Style index => format code
	 * @param array<int,bool>   $wanted   Shared strings to read, completed
	 * @return void
	 */
	protected function biffSheet($data, $pos, $sheet, $biff8, $codepage, array $formats, array &$wanted)
	{
		$length = strlen($data);
		$depth = 0;
		// The cell of a formula whose result is a text: the text is in the next STRING record
		$pending = null;
		while ($pos + 4 <= $length && !$this->over()) {
			$id = InboxCfbReader::u16($data, $pos);
			$size = InboxCfbReader::u16($data, $pos + 2);
			$at = $pos + 4;
			$pos = $at + $size;
			if ($pos > $length) {
				break;
			}
			if ($id === 0x0809) {
				$depth++;
				continue;
			}
			if ($id === 0x000A) {
				$depth--;
				if ($depth <= 0) {
					break;
				}
				continue;
			}
			if ($depth !== 1 || $size < 6) {
				// Records of a chart placed in the sheet, or too short for a cell
				continue;
			}
			$row = InboxCfbReader::u16($data, $at);
			$col = InboxCfbReader::u16($data, $at + 2);
			$format = function ($offset) use ($data, $formats) {
				$xf = InboxCfbReader::u16($data, $offset);
				return isset($formats[$xf]) ? $formats[$xf] : 'General';
			};
			switch ($id) {
				case 0x00FD:	// LABELSST: a text of the shared strings
					if ($size >= 10 && $this->room($sheet, $row, $col)) {
						$isst = InboxCfbReader::u32($data, $at + 6);
						$wanted[$isst] = true;
						if (!isset($this->sheets[$sheet]['cells'][$row][$col])) {
							$this->cells++;
						}
						$this->sheets[$sheet]['cells'][$row][$col] = array('s' => $isst);
					}
					break;
				case 0x0204:	// LABEL
				case 0x00D6:	// RSTRING
					if ($size >= 8 && $this->room($sheet, $row, $col)) {
						$this->put($sheet, $row, $col, $biff8 ? self::biffString(substr($data, $at + 6, $size - 6), 2) : self::bytes(substr($data, $at + 8, InboxCfbReader::u16($data, $at + 6)), $codepage));
					}
					break;
				case 0x0203:	// NUMBER
					if ($size >= 14 && $this->room($sheet, $row, $col)) {
						$f = $this->formatNumber(self::double(substr($data, $at + 6, 8)), $format($at + 4));
						$this->put($sheet, $row, $col, $f[0], $f[1]);
					}
					break;
				case 0x027E:	// RK: a number packed in 4 bytes
					if ($size >= 10 && $this->room($sheet, $row, $col)) {
						$f = $this->formatNumber(self::rk(InboxCfbReader::u32($data, $at + 6)), $format($at + 4));
						$this->put($sheet, $row, $col, $f[0], $f[1]);
					}
					break;
				case 0x00BD:	// MULRK: several RK of the same row
					for ($i = 0; $at + 4 + $i * 6 + 6 <= $pos - 2; $i++) {
						if ($this->room($sheet, $row, $col + $i)) {
							$f = $this->formatNumber(self::rk(InboxCfbReader::u32($data, $at + 6 + $i * 6)), $format($at + 4 + $i * 6));
							$this->put($sheet, $row, $col + $i, $f[0], $f[1]);
						}
					}
					break;
				case 0x0006:	// FORMULA: the result kept in the file
					$pending = null;
					if ($size >= 14 && $this->room($sheet, $row, $col)) {
						if (InboxCfbReader::u16($data, $at + 12) === 0xFFFF) {
							$kind = ord($data[$at + 6]);
							$byte = ord($data[$at + 8]);
							if ($kind === 0) {
								$pending = array($row, $col);
							} elseif ($kind === 1) {
								$this->put($sheet, $row, $col, $byte ? 'TRUE' : 'FALSE');
							} elseif ($kind === 2) {
								$this->put($sheet, $row, $col, isset(self::BIFF_ERRORS[$byte]) ? self::BIFF_ERRORS[$byte] : '#N/A');
							}
						} else {
							$f = $this->formatNumber(self::double(substr($data, $at + 6, 8)), $format($at + 4));
							$this->put($sheet, $row, $col, $f[0], $f[1]);
						}
					}
					break;
				case 0x0205:	// BOOLERR
					if ($size >= 8 && $this->room($sheet, $row, $col)) {
						$byte = ord($data[$at + 6]);
						$this->put($sheet, $row, $col, ord($data[$at + 7]) ? (isset(self::BIFF_ERRORS[$byte]) ? self::BIFF_ERRORS[$byte] : '#N/A') : ($byte ? 'TRUE' : 'FALSE'));
					}
					break;
				case 0x0207:	// STRING: the text of the formula just before (no row nor column of its own)
					if ($pending !== null) {
						$this->put($sheet, $pending[0], $pending[1], $biff8 ? self::biffString(substr($data, $at, $size), 2) : self::bytes(substr($data, $at + 2, InboxCfbReader::u16($data, $at)), $codepage));
						$pending = null;
					}
					break;
			}
		}
	}

	/**
	 * Shared strings of a workbook, only the ones the cells shown use
	 *
	 * @param string                        $data   Stream
	 * @param array<int,array{0:int,1:int}> $chunks Place and size of the SST record and of its CONTINUE records
	 * @param array<int,bool>               $wanted Indexes to read
	 * @return array<int,string>
	 */
	protected function biffStrings($data, array $chunks, array $wanted)
	{
		$out = array();
		$last = max(array_keys($wanted));
		$chunk = 0;
		$pos = $chunks[0][0] + 8;
		$end = $chunks[0][0] + $chunks[0][1];
		// Bytes of the header of a string: they may cross a CONTINUE record, which then adds nothing
		$take = function ($count) use ($data, $chunks, &$chunk, &$pos, &$end) {
			$bytes = '';
			while ($count > 0) {
				if ($pos >= $end) {
					if (!isset($chunks[$chunk + 1])) {
						return null;
					}
					$chunk++;
					$pos = $chunks[$chunk][0];
					$end = $pos + $chunks[$chunk][1];
					continue;
				}
				$n = min($count, $end - $pos);
				$bytes .= substr($data, $pos, $n);
				$pos += $n;
				$count -= $n;
			}
			return $bytes;
		};
		for ($i = 0; $i <= $last && !$this->over(); $i++) {
			$head = $take(3);
			if ($head === null) {
				break;
			}
			$chars = InboxCfbReader::u16($head, 0);
			$flags = ord($head[2]);
			$runs = 0;
			$extra = 0;
			if ($flags & 0x08) {
				$b = $take(2);
				if ($b === null) {
					break;
				}
				$runs = InboxCfbReader::u16($b, 0);
			}
			if ($flags & 0x04) {
				$b = $take(4);
				if ($b === null) {
					break;
				}
				$extra = InboxCfbReader::u32($b, 0);
			}
			$keep = isset($wanted[$i]);
			$text = '';
			$wide = (bool) ($flags & 0x01);
			while ($chars > 0) {
				if ($pos >= $end) {
					// The characters go on in a CONTINUE record, which begins by saying again if they are 16 bit
					if (!isset($chunks[$chunk + 1])) {
						break 2;
					}
					$chunk++;
					$pos = $chunks[$chunk][0];
					$end = $pos + $chunks[$chunk][1];
					if ($pos >= $end) {
						continue;
					}
					$wide = (bool) (ord($data[$pos]) & 0x01);
					$pos++;
					continue;
				}
				$n = min($chars, intdiv($end - $pos, $wide ? 2 : 1));
				if ($n <= 0) {
					// One byte left of a 16 bit character: the file is wrong
					break 2;
				}
				if ($keep && strlen($text) < self::MAX_CELL_LENGTH * 4) {
					$text .= mb_convert_encoding(substr($data, $pos, $n * ($wide ? 2 : 1)), 'UTF-8', $wide ? 'UTF-16LE' : 'ISO-8859-1');
				}
				$pos += $n * ($wide ? 2 : 1);
				$chars -= $n;
			}
			if ($keep) {
				$out[$i] = $text;
			}
			// Formats of parts of the text and phonetic guide: not shown
			if ($runs * 4 + $extra > 0 && $take($runs * 4 + $extra) === null) {
				break;
			}
		}

		return $out;
	}

	/**
	 * A text of a BIFF8 record (not continued): count, flags, characters
	 *
	 * @param string $bytes     Bytes from the count
	 * @param int    $countSize Bytes of the count: 1 or 2
	 * @return string UTF-8
	 */
	protected static function biffString($bytes, $countSize)
	{
		if (strlen($bytes) < $countSize + 1) {
			return '';
		}
		$chars = $countSize === 1 ? ord($bytes[0]) : InboxCfbReader::u16($bytes, 0);
		$flags = ord($bytes[$countSize]);
		$offset = $countSize + 1 + (($flags & 0x08) ? 2 : 0) + (($flags & 0x04) ? 4 : 0);
		if ($flags & 0x01) {
			return (string) mb_convert_encoding(substr($bytes, $offset, $chars * 2), 'UTF-8', 'UTF-16LE');
		}

		return (string) mb_convert_encoding(substr($bytes, $offset, $chars), 'UTF-8', 'ISO-8859-1');
	}

	/**
	 * A text of Excel 5/95, in the code page of the workbook
	 *
	 * @param string $bytes    Bytes
	 * @param int    $codepage Code page
	 * @return string UTF-8
	 */
	protected static function bytes($bytes, $codepage)
	{
		if ($bytes === '') {
			return '';
		}
		if ($codepage === 1200) {
			return (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE');
		}
		$from = $codepage === 10000 ? 'MACINTOSH' : ($codepage === 32768 ? 'MACINTOSH' : 'CP'.((int) $codepage ?: 1252));
		$text = function_exists('iconv') ? @iconv($from, 'UTF-8//IGNORE', $bytes) : false;

		return $text !== false && $text !== '' ? $text : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
	}

	/**
	 * @param string $bytes 8 bytes, little endian
	 * @return float
	 */
	protected static function double($bytes)
	{
		if (strlen($bytes) < 8) {
			return 0.0;
		}
		$v = unpack('e', $bytes);

		return (float) $v[1];
	}

	/**
	 * A number packed in 4 bytes: 30 bits of an integer or of the top of a double, sometimes divided by 100
	 *
	 * @param int $rk Value read
	 * @return float
	 */
	protected static function rk($rk)
	{
		if ($rk & 0x02) {
			$v = $rk >> 2;
			if ($v & 0x20000000) {
				$v -= 0x40000000;
			}
			$v = (float) $v;
		} else {
			$v = self::double("\0\0\0\0".pack('V', $rk & 0xFFFFFFFC));
		}

		return ($rk & 0x01) ? $v / 100 : $v;
	}
}
