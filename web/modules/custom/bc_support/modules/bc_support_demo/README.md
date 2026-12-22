# BC Support – Ét demosæt

Demo-modulet leverer ét samlet gentageligt demosæt:

- 5 demobrugere (2 kunder, 2 medarbejdere, 1 leder)
- 18 sager med aktiv, afventer, løst og lukket status
- 3 demo-grupper: Fredericia, Rebild og Drift
- 2 eksempelregler for afsenderdomæner
- Interne noter, loghændelser og flere tidligere lukkede sager

Demokunder bruger reserverede `.invalid` e-mailadresser, ikke rigtige adresser.
Reset afsender ingen e-mails.

## Indlæs på testinstallation

Kræver indstillingen `$settings['bc_support_demo_enabled'] = TRUE;`
og at modulet `bc_support_demo` er aktiveret.

Åbn `/admin/config/development/bc-support-demo`, bekræft og vælg
**Indlæs demosæt**. Hver indlæsning erstatter den tidligere generations
demosager, ikke rigtige importerede mailsager.

Administratorens egne grupper og regler bevares. Demo-brugernes
adgangskoder roteres ved hver indlæsning. Anvend one-time login
ved test. Demosager med mailimport-referencer beskyttes mod sletning.

Kun brugere med den begrænsede demoadministratorrettighed kan
bruge resetformularen. Må ikke aktiveres i produktion.
