# 14 — Email libere

`/admin/email` ("Scrivi email"): l'admin scrive un'email qualsiasi e la manda a
indirizzi singoli, clienti scelti dall'anagrafica e liste salvate.
Per le novità periodiche coi modelli grafici c'è la newsletter (docs/11); per
controllare le email automatiche c'è la prova email (docs/12).

## Messaggio

- **Grafica "Del sito"**: testata col logo e dati dell'azienda in fondo
  (`templates/emails/free.twig`, sulla base delle newsletter). Si scrive in
  **Visuale**, su un foglio che è l'email vera, oppure in **HTML**.
- **"Solo il mio HTML"**: l'email è quella incollata, solo codice e anteprima.
  Scatta da sola se si incolla un documento completo (`<html>`).
- **Anteprima** composta dal server, computer e telefono.
- `{nome}` diventa il nome del destinatario; se manca sparisce con lo spazio
  prima. I link `/catalogo` diventano indirizzi completi.
- Si tolgono script, iframe e attributi `on…`. A proteggere foglio e anteprime è
  comunque la loro CSP, senza script.
- "Le risposte arrivano a" imposta il `Reply-To` (default `CONTACT_EMAIL`).

## Destinatari

Indirizzi incollati in qualsiasi forma (virgole, a capo, `Nome <email>`, righe
CSV: `AddressList`), clienti attivi con ricerca, liste salvate. Un indirizzo che
compare più volte riceve una sola email; ognuno riceve la sua e non vede gli altri.

## Tipo e consenso

Il tipo si sceglie ogni volta, senza un valore già pronto:

| | Comunicazione | Promozionale |
|---|---|---|
| Cliente registrato | sempre | solo se iscritto alla newsletter |
| Altro indirizzo | sempre | solo se è scritto come ha dato il consenso (sulla lista, o sul messaggio per quelli digitati) |
| Chi si è disiscritto | sempre | mai |
| Link di disiscrizione | no | sì, anche con un clic dal client di posta |

- Un indirizzo digitato che è di un cliente segue le scelte del cliente.
- Prima dell'invio la pagina elenca chi la riceve e chi è escluso, col motivo.
  Il consenso si ricontrolla al momento della spedizione.
- Il "no" di chi non è cliente resta in `mailing_contacts` anche se la lista
  viene eliminata, e un nuovo consenso dichiarato non lo annulla.
- Il link è lo stesso della newsletter, `/newsletter/disiscrivi/{token}`; quello
  di un cliente lo toglie anche dalla newsletter.
- Nel codice, `{disiscrizione}` come indirizzo di un link decide dove metterlo;
  altrimenti si aggiunge in fondo.

> La scelta tra i due tipi è dell'admin: il sito non può sapere se un testo è
> promozionale.

## Invio

Stesse tabelle e stesso cron della newsletter: riga in `newsletter_campaigns` con
`kind = 'free'` (opzioni e destinatari nel JSON `params`) e coda in
`newsletter_sends`. `bin/send-newsletter.php` spedisce prima le email libere, poi
la newsletter, dentro lo stesso tetto `NEWSLETTER_PER_MINUTE`. Parte quindi entro
un minuto. Prova, ferma, riprova e duplica funzionano come nella newsletter.
`findCampaign()` e `listCampaigns()` non vedono le email libere, e viceversa.

## Tabelle (migrazione 0026)

`mailing_lists`, `mailing_list_members`, `mailing_contacts` (consenso dichiarato e
disiscrizione di chi non è cliente).

## Non in scope (v1)

Allegati, caricamento di immagini (serve un indirizzo già online),
programmazione a data e ora, versione inglese del testo.
