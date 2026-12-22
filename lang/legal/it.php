<?php

declare(strict_types=1);

/**
 * Testi legali in italiano (docs/13-legal.md): fonte di verità, stessa
 * struttura in lang/legal/en.php.
 *
 *  - `:nome` = dato preso dalla configurazione (LegalPages::values());
 *  - `:vat_part` e `:rea_part` spariscono se il dato manca: niente segnaposto,
 *    le pagine sono pubbliche.
 *
 * A ogni modifica sostanziale aggiornare LegalPages::VERSION.
 */
return [
    'privacy' => [
        'title' => 'Informativa sulla privacy',
        'intro' => 'Questa informativa spiega quali dati personali trattiamo su :site, perché, per quanto tempo e quali diritti hai (artt. 13 e 14 del Regolamento UE 2016/679, «GDPR»).',
        'sections' => [
            [
                'title' => 'Titolare del trattamento',
                'text' => [
                    ':company, :owner, sede: :registered_office:vat_part.',
                    'Per qualsiasi richiesta sui tuoi dati scrivi a :email.',
                ],
            ],
            [
                'title' => 'Quali dati trattiamo',
                'list' => [
                    'Richiesta di profilo e account: azienda, partita IVA, nome e cognome del referente, email, telefono, indirizzo, paese, lingua e note che scrivi tu. La password è conservata solo in forma cifrata non reversibile.',
                    'Richieste d\'ordine: dati di contatto e di fatturazione, indirizzo di consegna, prodotti, importi e note.',
                    'Destinatario della consegna: se fai spedire a un tuo cliente, il suo nome, indirizzo e telefono, che ci comunichi tu.',
                    'Newsletter: la tua scelta, quando e come l\'hai fatta e l\'elenco degli invii.',
                    'Dati tecnici: indirizzo IP e tipo di browser salvati con le richieste di profilo e d\'ordine, tentativi di accesso, registri tecnici del server.',
                ],
                'text' => [
                    'Non ti chiediamo dati di carte di pagamento: si paga solo con bonifico. Non facciamo profilazione né prendiamo decisioni automatizzate che ti riguardano.',
                ],
            ],
            [
                'title' => 'Perché li usiamo e su quale base',
                'list' => [
                    'Valutare la richiesta di profilo, gestire l\'account, gli ordini, i pagamenti, le consegne e l\'assistenza: esecuzione del contratto o di misure precontrattuali (art. 6.1.b GDPR) e, per i dati di referenti e destinatari, legittimo interesse a svolgere la fornitura (art. 6.1.f).',
                    'Fatturazione, contabilità e obblighi fiscali: obbligo di legge (art. 6.1.c).',
                    'Sicurezza del sito, prevenzione di abusi e tutela dei nostri diritti: legittimo interesse (art. 6.1.f).',
                    'Newsletter con novità e offerte: consenso (art. 6.1.a), facoltativo. Puoi revocarlo quando vuoi dal tuo account o dal link in ogni email, senza effetti su account e ordini.',
                ],
                'text' => [
                    'I campi obbligatori dei moduli servono ad attivare il profilo o a evadere l\'ordine: senza, non possiamo procedere.',
                ],
            ],
            [
                'title' => 'A chi li comunichiamo',
                'text' => ['Non vendiamo i tuoi dati. Li comunichiamo solo a chi serve per fornire il servizio:'],
                'list' => [
                    'il fornitore che prepara e spedisce la merce, e i corrieri: nome, indirizzo, telefono ed email di contatto per la consegna;',
                    'il fornitore del server che ospita il sito: :hosting;',
                    'il fornitore del servizio di invio email: :email_provider;',
                    'chi cura lo sviluppo e la manutenzione del sito, solo quando serve per l\'assistenza tecnica;',
                    'banca, commercialista e consulenti, per pagamenti e adempimenti;',
                    'autorità pubbliche, quando la legge lo impone.',
                ],
            ],
            [
                'title' => 'Contenuti caricati da altri siti',
                'text' => [
                    'Alcune immagini dei prodotti sono sui server del fornitore o del nostro sito principale, e il marchio «Realizzato da Alpacode» nel piè di pagina viene da alpacode.it. Per mostrarli il tuo browser si collega a quei server, che ricevono il tuo indirizzo IP e i dati tecnici della connessione.',
                    'I link a WhatsApp e al nostro sito principale portano su servizi con le loro informative.',
                ],
            ],
            [
                'title' => 'Trasferimenti fuori dallo Spazio economico europeo',
                'text' => [
                    'Se spediamo nel Regno Unito o in Svizzera, i dati di consegna arrivano ai corrieri in quei paesi, che la Commissione europea riconosce come adeguati. Amazon Web Services può trattare dati anche negli Stati Uniti, sulla base di una decisione di adeguatezza della Commissione europea (Data Privacy Framework) o di clausole contrattuali standard. Se un altro destinatario tratta dati fuori dallo Spazio economico europeo, il trasferimento avviene solo con una delle garanzie previste dagli artt. 44-49 GDPR. Puoi chiederci quali scrivendo a :email.',
                ],
            ],
            [
                'title' => 'Per quanto tempo li conserviamo',
                'list' => [
                    'Ordini, pagamenti e documenti contabili: 10 anni, come richiede la legge (art. 2220 del codice civile).',
                    'Account: fino alla cancellazione, che puoi chiedere in qualsiasi momento.',
                    'Richieste di profilo non approvate: 12 mesi.',
                    'Newsletter: fino alla revoca del consenso; la prova della scelta per i 24 mesi successivi.',
                    'Tentativi di accesso: circa 7 giorni.',
                    'Registri tecnici del server: 6 mesi. Copie di sicurezza: finché servono a ripristinare il servizio, poi sono sostituite da copie più recenti.',
                ],
            ],
            [
                'title' => 'I tuoi diritti',
                'text' => [
                    'Puoi chiedere l\'accesso ai tuoi dati, la rettifica, la cancellazione, la limitazione, la portabilità e opporti ai trattamenti basati sul legittimo interesse (artt. 15-22 GDPR). Puoi sempre opporti all\'uso dei dati per marketing. Scrivi a :email: rispondiamo entro un mese.',
                    'Puoi anche presentare reclamo al Garante per la protezione dei dati personali (www.garanteprivacy.it) o all\'autorità del paese in cui vivi o lavori.',
                ],
            ],
            [
                'title' => 'Se sei il destinatario di una consegna',
                'text' => [
                    'Abbiamo ricevuto nome, indirizzo e telefono dal rivenditore da cui hai acquistato e li usiamo solo per farti arrivare la merce e per gli obblighi di legge collegati. Hai gli stessi diritti descritti sopra.',
                ],
            ],
        ],
    ],

    'cookie' => [
        'title' => 'Cookie e memoria del browser',
        'intro' => 'Il nostro sito usa solo strumenti tecnici, necessari per farlo funzionare o per ricordare una tua scelta. Non usiamo cookie statistici, pubblicitari o di profilazione: per questo non trovi un banner che ti chiede il consenso.',
        'sections' => [
            [
                'title' => 'Che cosa salviamo',
                'list' => [
                    'b2b_session (cookie): tiene aperta la sessione e ricorda accesso, carrello, lingua, paese e preferenze, e protegge i moduli. Si cancella quando chiudi il browser; se scegli «Ricordami» dura :session_days giorni.',
                    'scs-catalog-howto (memoria locale del browser): ricorda se hai aperto o chiuso il riquadro con le istruzioni del catalogo. Resta finché non la cancelli.',
                    'scs:catalog-search-draft (memoria della scheda): conserva per un attimo il testo che stai cercando mentre la pagina si aggiorna. Si cancella subito dopo o alla chiusura della scheda.',
                ],
            ],
            [
                'title' => 'Contenuti di altri siti',
                'text' => [
                    'Le immagini di alcuni prodotti e il marchio «Realizzato da Alpacode» arrivano da altri server (vedi l\'informativa sulla privacy). Li usiamo solo per mostrare quei contenuti, non per seguirti. Il marchio Alpacode non salva nulla nel tuo browser. I server delle immagini ricevono il tuo indirizzo IP e possono usare cookie propri, secondo le loro regole.',
                ],
            ],
            [
                'title' => 'Come cancellarli',
                'text' => [
                    'Puoi cancellare o bloccare cookie e memoria dalle impostazioni del browser. Senza b2b_session non puoi accedere né inviare i moduli.',
                    'Se in futuro aggiungeremo strumenti non tecnici, ti chiederemo prima il consenso.',
                ],
            ],
        ],
    ],

    'terms' => [
        'title' => 'Condizioni generali di vendita',
        'intro' => 'Queste condizioni regolano l\'uso di :site e gli ordini tra :company (di seguito «noi») e i rivenditori che acquistano con partita IVA (di seguito «cliente»).',
        'sections' => [
            [
                'title' => 'Chi vende',
                'text' => [':company, :owner, sede: :registered_office:vat_part:rea_part. Contatti: :email.'],
            ],
            [
                'title' => 'A chi è riservato il servizio',
                'text' => [
                    'Vendiamo solo a chi acquista nell\'esercizio della propria attività, con partita IVA. Non vendiamo a consumatori: il diritto di recesso previsto dal Codice del consumo non si applica.',
                    'Il profilo si attiva dopo la nostra verifica dei dati. Il cliente garantisce che i dati sono corretti e aggiornati e custodisce le proprie credenziali.',
                ],
            ],
            [
                'title' => 'Prodotti e prezzi',
                'text' => [
                    'Il catalogo mostra modelli, taglie e disponibilità, che cambiano di frequente. Le immagini sono indicative.',
                    'I prezzi sono in euro, IVA esclusa. Prima dell\'invio il riepilogo mostra merce, spedizione e trattamento IVA secondo il paese e la partita IVA indicati.',
                    'Marchi e nomi dei prodotti appartengono ai rispettivi titolari.',
                ],
            ],
            [
                'title' => 'Ordine e conclusione del contratto',
                'list' => [
                    'L\'ordine minimo è di :min_items pezzi, anche misti.',
                    'Il cliente compone il carrello, compila i dati, controlla il riepilogo e invia la richiesta d\'ordine. Prima dell\'invio può correggere o annullare tutto; dopo, può scriverci.',
                    'La richiesta è una proposta d\'acquisto. Riceve subito un\'email con riepilogo e istruzioni di pagamento.',
                    'Il contratto si conclude quando, ricevuto il pagamento, inviamo l\'email di conferma dell\'ordine.',
                    'Conserviamo la richiesta in formato elettronico; chi ha un account personale la ritrova lì. Il contratto è disponibile in italiano e in inglese.',
                ],
            ],
            [
                'title' => 'Pagamento e documenti',
                'text' => [
                    'Si paga solo con bonifico bancario, con le coordinate e la causale indicate nell\'email. Il pagamento va eseguito entro 7 giorni dalla richiesta; dopo questo termine possiamo annullarla, perché prezzi e disponibilità cambiano di frequente.',
                    'Con la conferma inviamo una ricevuta pro-forma, che non è un documento fiscale. La fattura segue le norme applicabili.',
                ],
            ],
            [
                'title' => 'Disponibilità',
                'text' => [
                    'Verifichiamo la disponibilità all\'invio della richiesta. Se un articolo si esaurisce prima della conferma avvisiamo il cliente e concordiamo come modificare l\'ordine; se non c\'è accordo, rimborsiamo quanto già pagato per gli articoli mancanti.',
                ],
            ],
            [
                'title' => 'Spedizione e consegna',
                'text' => [
                    'Spediamo nei 27 paesi dell\'Unione europea, nel Regno Unito e in Svizzera. La consegna avviene di norma in :days_min-:days_max giorni lavorativi dalla conferma dell\'ordine; è un tempo indicativo.',
                    'La spedizione è gratuita da :free_from paia in su, altrimenti costa :fee (IVA esclusa). Per le consegne fuori dall\'Unione europea, dazi, imposte all\'importazione e oneri doganali sono a carico del cliente.',
                ],
            ],
            [
                'title' => 'Consegna diretta a un cliente del rivenditore',
                'text' => [
                    'Il cliente può chiederci di spedire a un proprio acquirente. Il contratto resta tra noi e il cliente, che è l\'unico venditore verso il proprio acquirente.',
                    'Il cliente ci comunica solo i dati necessari alla consegna, garantisce di poterlo fare e informa il destinatario.',
                ],
            ],
            [
                'title' => 'Difetti e resi',
                'text' => [
                    'Si applicano le garanzie di legge sulla vendita tra imprese (artt. 1490 e seguenti del codice civile), compreso l\'obbligo di denunciare i vizi entro 8 giorni dalla scoperta (art. 1495). Le segnalazioni vanno inviate a :email con numero d\'ordine e foto.',
                    'I resi per motivi diversi da difetti o errori di spedizione si accettano solo se concordati prima per iscritto; la merce va restituita nuova, nella confezione originale e a spese del cliente. Se l\'errore o il difetto dipende da noi, il ritiro è a nostro carico.',
                ],
            ],
            [
                'title' => 'Dati personali',
                'text' => ['Trattiamo i dati personali come descritto nell\'informativa sulla privacy, pubblicata su questo sito.'],
            ],
            [
                'title' => 'Legge applicabile e controversie',
                'text' => [
                    'Si applica la legge italiana. Per le controversie è competente il giudice individuato secondo la legge.',
                    'A ogni ordine si applica la versione delle condizioni in vigore quando viene inviata la richiesta.',
                ],
            ],
        ],
    ],
];
