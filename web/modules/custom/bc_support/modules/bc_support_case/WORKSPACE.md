# BC Support – Intern sagsvisning

Intern URL: /support/sager/{case_id}

Funktioner: fanerne Generelt, Svar, Historik og Audit log; AJAX-hurtigredigering
af gruppe, ansvarlig, sagstype, status og prioritet; intern note og udgående svar.

Konfiguration af grupper og sagstyper: /admin/config/services/bc-support-case
Kun brugere med tilladelsen view bc support audit kan se teknisk auditlog.

Opgrader database med drush updatedb -y, derefter drush cr.
Den eksisterende tabel bc_support_case bevares og udvides. Interne noter
og afsendte svar ligger i bc_support_case_message; ændringsloggen i
bc_support_case_activity.

Udgående svar er DEAKTIVERET som standard og kræver afsenderadresse samt
aktivering på /admin/config/services/bc-support-mail/settings.
Mailtransporten skal være testet før aktivering.
En accepteret SMTP-afsendelse er ikke det samme som bekræftet levering.
Ved afsendelsesfejl gemmes svaret ikke som sendt; mailfejl logges.
Ved databasefejl efter en accepteret afsendelse kan dubletter forekomme
ved gentagelse; kontrollér mailtransporten inden nyt forsøg.

Begrænsninger: Udgående svar er tekst-only og understøtter endnu ikke
vedhæftninger. Indgående rasterbilleder fra mail vises adgangskontrolleret.

Test: Åbn sag 14 som medarbejder. Skift status, tildel dig selv og kontrollér
at ændringer bliver gemt. Tilføj intern note og verificér at kunden ikke ser
den på /support/mine/14. Auditfanen skal kræve særskilt tilladelse.
Test adgang til andre kunders sager og billeder, før produktionsbrug.

## Design og vedhæftninger (2026-11)

Intern sag anvender dashboardets blå/hvide design. Den store grønne
hurtigredigering er nu et kompakt hvidt panel med grøn kant.

Fanen Svar tillader op til 3 filer, maks. 4 MB hver og 8 MB i alt.
Tilladte filtyper: PDF, TXT, JPG, JPEG, PNG, WebP, DOCX og XLSX.
Vedhæftninger gemmes først i den beskyttede bc_support_case_reply_file
tabel efter accepteret afsendelse; download sker via adgangskontrolleret
route /support/svar/fil/{file_id}. Samme modtager kan se filer i kundeportalen.

Drupal Mail API har ikke universel vedhæftningsstøtte. Derfor afvises
mail med vedhæftninger, hvis der ikke findes et kendt MIME-kompatibelt
mailplugin (SMTP, Mime Mail, Symfony Mailer Lite) eller Email Attachment
Helper. Dette skal verificeres på det konkrete site. Svar uden vedhæftninger
bruger fortsat den almindelige mailtransport.

Vigtigt: Mailmanagerens sjette argument er Reply-To, ikke From.
Den konfigurerede supportadresse sættes derfor eksplicit i hook_mail.

Databaseopdatering bc_support_case_update_11002 opretter fillagertabellen.
Mailafsendelse sker kun, når outbound_reply_enabled er aktiv.
Filer bliver ikke vedhæftet historiske svar automatisk.

## Sidepanel og dynamiske grupper (december 2026)

Begge interne sider /support/sager og /support/sager/{case_id} viser
en sidemenu med Start, hurtigfilter og ticketgrupper.
På sagsdetaljer vises sagsnummer, kunde, gruppe, ansvarlig, type,
status og prioritet. Ingen rating.

Hurtigfiltre: Indbakke (kun aktive), Mine sager, Ikke tildelt og
Lukkede / løste. Ticketgrupper kan både indeholde manuelt tildelte
sager og dynamiske e-mailmatch.

Konfigurér under /admin/config/services/bc-support-case.
Tilføj gruppen Fredericia og eksempelreglen:

  Fredericia|@fredericia.dk

Reglen matcher den oprindelige afsender på indgående e-mails eller
mailadressen på brugeren, der oprettede en sag via web.
Flere regler for samme gruppe er tilladt, inklusive præcise adresser.
Automatiske grupper er et VISNINGSFILTER og ændrer ikke support_group
på eksisterende tickets. Manuel gruppering fungerer som hidtil.
En kommune/organisation udledes ikke af fritekst eller geografi;
tilføj alle kendte domæner/adresser for at dække kommunen.

Update 11003 tilføjer konfigurationen uden at ændre eksisterende
sager eller demodata.

Test både ?queue=inbox, ?queue=mine, ?queue=unassigned, ?queue=closed,
og ?queue=group&group=Fredericia. Verificér at kunde-rollen ikke kan
åbne medarbejderoversigten eller interne sagsdetaljer.
