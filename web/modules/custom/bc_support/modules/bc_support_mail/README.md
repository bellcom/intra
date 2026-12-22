# BC Support – Mail

## Administration

- Mailindstillinger: `/admin/config/services/bc-support-mail/settings`
- Manuel import: `/admin/config/services/bc-support-mail`
- Kundeinvitationer: `/admin/config/services/bc-support-mail/invitation`

Konfigurér server, port, mappe, brugernavn, import og invitationer i
Drupals administrationsside. Der er ingen miljøspecifikke mailadresser
eller servernavne i repository.

Felterne gemmes i `bc_support_mail.settings` (Drupal Configuration API).
Adgangskoden er bevidst ikke en del af konfigurationseksport. Ved indtastning
i administrationssiden gemmes den i Drupal State (databasen), hvilket er
egnet til test; databaseadministratorer og backups kan dog læse den.

På produktionsmiljøer anbefales et separat secret backend eller en lokal,
rettighedsbeskyttet fil. Hvis den ønskes overstyret via settings.php,
kan en miljøspecifik værdi sættes i `$settings['bc_support_mail']['password']`.
Det samme gælder de øvrige felter. Overstyrede felter kan ikke ændres i UI.

Eksisterende legacy-overrides i `settings.php` virker fortsat indtil de
fjernes, også de tidligere separate toggles. Migrér først oplysningerne til
UI, kontrollér forbindelsen, og fjern derefter overrides.

IMAP-importen kan køres manuelt eller via Drupal-cron og behandler højst 20
ubehandlede mails pr. kørsel. En vedvarende IMAP UID-position gør, at en kø
kan indhentes over flere kørsler. Første kørsel starter højst 20 mails tilbage
for at undgå utilsigtet masseimport af historisk mail. Mailboksen ændres ikke.
Indgående billeder og PDF-/tekstvedhæftninger gemmes privat, med særskilt
adgangskontrol til hver besked. Udgående vedhæftninger understøttes direkte af SMTP-modulets
`Drupal\\smtp\\Plugin\\Mail\\SMTPMailSystem`, også når det er valgt som
afsender via Mail System (`Drupal\\mailsystem\\Adapter`). BC Support
kontrollerer den faktisk konfigurerede afsender for `bc_support_case/staff_reply`;
det er ikke nok, at SMTP-modulet blot er installeret. Andre mailbackends
kræver særskilt verificeret integration. Email Attachment Helper er ikke
påkrævet for Drupal SMTP. Test altid med en modtaget mail og kontrollér
både vedhæftninger, HTML-formatering og mailtrådning før produktionsbrug.

Kundeportalen viser alene supportsvar adresseret til den verificerede
kundemail (Til eller CC), og kun for sager kunden har adgang til.
Interne noter vises aldrig i kundeportalen.

Kundeinvitationer kræver en fungerende og verificeret udgående mailtransport,
før funktionen aktiveres.

## Automatisk import og kundeaktivering

Når `enabled` og `auto_import_enabled` er aktive, henter **Drupal-cron
for dette site** nye mails. Ved nye afsendere oprettes en blokeret konto,
og hvis `customer_invites_enabled` er aktiv, sendes ét engangsaktiveringslink
automatisk til denne nye konto. Importen opretter aldrig nye adgangsrettigheder
på allerede eksisterende konti. En aktivering kræver fortsat kontrol over
den modtagende e-mailkonto.

Den manuelle import udløser samme automatiske invitation ved nye kunder.
Tidligere importerede mails udløser ikke en ny invitation. Fejlet
mailafsendelse logges, men den importerede sag bibeholdes. Genudsendelse
kan foretages fra administratorformularen.

Aktivér først SMTP/mailtransport i test og derefter automatisk invitation.
Der er risiko for uønskede invitationer ved forfalskede afsenderheaders.
Opsæt mailfilter, rate limiting og DMARC/SPF-validering før produktionsbrug.
