# Delivery reports of a mail written in our name, attached mails

A fraudster can write any address as the sender of a mail, ours included: `admin@our-domain` sending a fake
« your password expires » to `contact@our-domain`. When the receiving server refuses it (SPF, DMARC), the server that
sent it returns a delivery report to the address written as sender, so to us. This is called backscatter.

Read as is, such a report looks like « a mail left from us and failed », and its attached copy shows
`From: admin@our-domain` like a mail received. Even an administrator may believe that one of the servers was
compromised; a user may click the link of the copy. Since 1.165.0 Inbox says where the mail of a report probably came
from, and never shows an attached mail as if its head were proven.

## The report: did the mail leave from here?

When a delivery report has failed recipients and the mail claims a sender in one of our domains (domains of the
addresses of the mailboxes; a public service such as gmail.com never counts), Inbox reads clues in the report and in
its copy (`InboxBounce::origin()`):

| Clue | Meaning |
|---|---|
| No trace of the sending | Its Message-ID is neither in the journal of the mails sent by Inbox, nor in an event of Dolibarr, nor in a folder Sent. A tool of ours outside Inbox (shop, newsletter) is not visible here. |
| Refused by our own server | The refused recipient is in one of our domains, and the report comes from a server of elsewhere. |
| Refusal for authentication | Status 5.7.23 to 5.7.27, or SPF, DKIM, DMARC named by the server. |
| No signature of our domain | The copy has no DKIM signature of our domain, and the report comes from a server of elsewhere: our mails leave signed. |
| False signature of our domain | The copy carries a DKIM signature of our domain that does not verify. |
| Submitted elsewhere | The oldest `Received` of the copy is not one of our servers (detail only). |

The signature of the copy is checked by Inbox itself (`InboxDkimVerify`, RSA and Ed25519), with the public key read in
the DNS of **our own domain**: nothing else leaves the server. The `Authentication-Results` written in a copy are never
believed. A copy cut by the server that returned it is « unverifiable », neither a proof nor a clue.

Three issues:

- **Probably written in our name** (red): no trace, sender in our domain, no valid signature of ours, and at least one
  strong clue. The banner explains what happened, says the mailbox is not necessarily hacked and that the attached copy
  is the fraudulent mail; the clues and the lines of the report are under « Why we think so ». The copy gets the
  warning « Copy of the fraudulent mail ».
- **Signed by our domain without a trace** (orange): the copy carries a valid signature of our domain, but no sending
  here remembers it. If no other tool of the company sends with this domain, a password or a server may have been
  misused. A manager of the mailboxes may click « This is one of our sending tools » (confirmation): the signature
  `domain:selector` is added to Settings > Anti-spam, « Sending tools signed with your domain »
  (`INBOX_KNOWN_DKIM_SELECTORS`), and the reports of the mails it signs are shown as before.
- **Anything else**: the report is shown as before (a mail really sent to a wrong address, for instance).

A report about a mail that did not leave from the mailbox never rang a bell nor added an event (1.25.0); this does not
change.

## Attached mails

A mail attached (`.eml`, `.msg`, `message/rfc822`) opened in the viewer has a bar above it, outside the frame of the
mail (its HTML cannot imitate the bar):

- always, in grey: « the sender, recipients and date are written by whoever made this mail; nothing here verifies
  them »;
- orange when it presents itself as one of our domains or a recognized domain (except the copy of a mail we really
  sent);
- red for a lookalike of our domain or of a recognized domain, or for the copy of a mail written in our name.

The head shown in the frame is captioned « According to the attached mail (not verified) », in grey, with the date as
written in the mail (its time zone helps to see where it comes from).

The links of an attached mail follow the checks of the reading: real address in the bar at hover, a text that shows
another site, lookalikes. A link that carries one of our addresses to a site of elsewhere (`?email=contact@…`, URL
encoded or base64) is said in the bar: it is how the fake login pages work. In the copy of a mail written in our name,
the links are disabled: no click, no middle click, no « open in a new tab »; the real address stays readable in the
bar to report it.

## Limits

- Inbox only sees the sendings it knows: a shop or a newsletter that sends with our domain without its own signature is
  not visible, hence the wording « probably » and « no trace here ».
- If another tool signs with the same selector as our mail server, declaring it a known tool also silences the reports
  of the mail server: prefer a selector of its own for each tool.
