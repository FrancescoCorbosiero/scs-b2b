# 12 — Prova email

`/admin/prova-email`: anteprima e invio di prova di **tutte** le email della
piattaforma, per controllarle senza creare ordini o account finti.

## Cosa fa

- **Elenco**: ordini e pro-forma, accessi, newsletter (ogni modello, più quelle
  scritte dall'admin), avvisi all'admin.
- **Dati**: d'esempio (nome, paese e paia modificabili, con spedizione e IVA
  calcolate come nelle richieste vere) oppure presi da uno degli ultimi 50
  ordini, pro-forma, clienti, richieste di accesso o newsletter.
- **Lingua**: quella del cliente, italiano o inglese. Le email all'admin sono
  solo in italiano.
- **Anteprima**: computer, telefono, solo testo; oggetto, "Rispondi a" e PDF.
- **Invio**: una o più email a uno o più indirizzi, senza tetto. La pagina fa
  una richiesta per ogni coppia email/indirizzo: nessuno vede gli altri, un
  errore non ferma il resto e si possono riprovare solo quelle non partite. Gli
  ultimi indirizzi restano nel browser (`localStorage`), non a DB.
- **Server di posta**: mittente, server e controllo di connessione e credenziali
  SMTP senza spedire nulla.

## Come funziona

`EmailTestService` chiama i mailer veri dentro `SmtpMailer::capture()`, che
trattiene l'email invece di spedirla: la prova è sempre uguale all'originale.
Gli avvisi escono da `failedMessage()` / `downMessage()` e simili dei rispettivi
mailer, senza passare dalla logica che segna l'avviso come notificato.

## Garanzie (testate in `EmailTestServiceTest`)

- Nessuna scrittura a DB: nessun numero PF o DDT consumato, nessun token emesso (i
  link di invito e reset sono finti), nessuno stato "inviata".
- Parte solo verso l'indirizzo scritto, mai al cliente del record scelto, e
  senza `Reply-To`.
- Con dati veri i **costi fornitore** si tolgono sempre, anche dall'email
  admin: gli indirizzi di prova sono liberi (Regola d'oro 1). Quelli
  dell'esempio sono inventati.
- L'HTML si mostra in un iframe `sandbox` senza script, con CSP propria
  (`frame-ancestors 'self'`, che prevale su `X-Frame-Options`).

## Aggiungere un'email

Una voce in `EmailTestService::TYPES`, il ramo in `compose()` e il testo
`emailtest.type_{chiave}` in `lang/it.php`.
