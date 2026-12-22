# Customer activation and portal — test version

This version separates creating a pending Drupal user from verifying mailbox ownership.

* When IMAP receives an unknown sender it creates a **blocked** account with
  username = email, random unknown password and `bc_support_customer` role.
* A privileged operator can send a verification invitation from
  `/admin/config/services/bc-support-mail/invitation`.
* Sending is disabled by default. Enable it **only after** testing SMTP/mail transport:
  aktivér 'Kundeaktiveringsmails' på modulets administrationsside.
* Activation links expire after 24 hours; the latest issued link is single-use.
  The activation form lets the recipient choose their initial password and
  atomically activates the account and records the verified email. It does
  **not** log in the recipient, even if another Drupal user is already signed in.
  The account owner then logs in with their email and chosen password.
* A customer with the `access bc support own cases` permission sees
  `/support/mine` and `/support/mine/{case_id}`. They never gain access to
  the internal `/support/sager` routes.
* A mail-created case is listed for a customer only after the account's
  email has been verified and matches an incoming message sender.
  Merely spoofing an email never gives access to another account.
* **Limitations:** Mail headers alone are untrusted. There is no authenticated
  outgoing reply flow, and support case attachments are not available.
  Do not use this preview with real customer data until full access/security
  testing, outbound mail checks, and data-retention review are completed.
