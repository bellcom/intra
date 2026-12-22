# BC Support

Bellcoms selvstændige supportplatform til Drupal 11.

## Struktur

Grundmodulet `bc_support` stiller en beskyttet startside til rådighed på `/support`.
Kommende funktioner udvikles som uafhængige undermoduler, eksempelvis
`bc_support_customer`, `bc_support_mail` og `bc_support_inbound`.

## Krav

- Drupal 11
- PHP 8.3 eller nyere
- Composer

## Installation i en eksisterende Drupal-installation

Tilføj dette VCS-repository i projektets `composer.json` og installer pakken
`bellcom/bc-support`. Projektets Composer installer-path skal placere pakken
under `web/modules/custom/bc_support`.

Aktivér derefter modulet:

```sh
vendor/bin/drush en bc_support -y
vendor/bin/drush cr
```

Besøg `/support` med en bruger, der har tilladelsen
`administer bc support`. Drupal-bruger 1 har normalt automatisk adgang.

## Principper

- BC Support ejer ingen Fredericia-specifik konfiguration.
- Ingen credentials eller installationsspecifikke settings-filer i repositoryet.
- OG, Views og andre eksisterende moduler genbruges gennem separate integrationer.
- UI og supportfunktioner udvikles uafhængigt af intranettets design.
