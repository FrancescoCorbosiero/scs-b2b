<?php

declare(strict_types=1);

use App\Controller\AccountController;
use App\Controller\AdminAccountRequestController;
use App\Controller\AdminController;
use App\Controller\AdminCustomProductController;
use App\Controller\AdminEmailTestController;
use App\Controller\AdminIntegrationController;
use App\Controller\AdminMailingController;
use App\Controller\AdminNewsletterController;
use App\Controller\AdminProformaController;
use App\Controller\AdminTransportDocumentController;
use App\Controller\AdminUserController;
use App\Controller\AdminWarehouseController;
use App\Controller\CartController;
use App\Controller\CatalogApiController;
use App\Controller\CatalogController;
use App\Controller\ContactController;
use App\Controller\DropshipController;
use App\Controller\LegalController;
use App\Controller\LoginController;
use App\Controller\NewsletterController;
use App\Controller\OrderController;
use App\Controller\PageController;
use App\Controller\PreferenceController;
use App\Middleware\AdminAuthMiddleware;
use App\Middleware\CatalogAuthMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return static function (App $app): void {
    // ── Sito pubblico (senza login, indicizzabile — docs/06) ────────
    $app->get('/', [PageController::class, 'home']);
    // vetrina: lo stesso catalogo SENZA prezzi, pubblica ma noindex (docs/06)
    $app->get('/vetrina', [CatalogController::class, 'showcase']);
    // API catalogo per i siti collegati (docs/10): token Bearer, solo feed, mai offer_price
    $app->get('/api/v1/catalogo', [CatalogApiController::class, 'catalog']);
    $app->get('/spedizioni', [PageController::class, 'shipping']);
    $app->get('/come-ordinare', [PageController::class, 'howToOrder']);
    $app->get('/richiedi-accesso', [PageController::class, 'signupForm']);
    $app->post('/richiedi-accesso', [PageController::class, 'signupSubmit']);

    // pagine legali (docs/13): sempre pubbliche, noindex
    $app->get('/privacy', [LegalController::class, 'privacy']);
    $app->get('/cookie', [LegalController::class, 'cookie']);
    $app->get('/termini', [LegalController::class, 'terms']);

    // link delle email della newsletter (token nell'URL, niente login — docs/11)
    $app->get('/newsletter/disiscrivi/{token}', [NewsletterController::class, 'unsubscribeForm']);
    $app->post('/newsletter/disiscrivi/{token}', [NewsletterController::class, 'unsubscribe']);
    $app->get('/newsletter/iscriviti/{token}', [NewsletterController::class, 'subscribeForm']);
    $app->post('/newsletter/iscriviti/{token}', [NewsletterController::class, 'subscribe']);

    // ── Pubbliche (solo login) ───────────────────────────────────────
    $app->get('/login', [LoginController::class, 'form']);
    $app->post('/login', [LoginController::class, 'submit']);
    $app->post('/logout', [LoginController::class, 'logout']);

    // la lingua si cambia anche dalle pagine pubbliche; taglie EU/US e
    // densità griglia servono anche alla vetrina (solo preferenze di sessione)
    $app->post('/lingua', [PreferenceController::class, 'setLocale']);
    $app->post('/taglie', [PreferenceController::class, 'setSizeSystem']);
    $app->post('/griglia', [PreferenceController::class, 'setGridSize']);

    $app->get('/admin/login', [AdminController::class, 'loginForm']);
    $app->post('/admin/login', [AdminController::class, 'loginSubmit']);
    $app->post('/admin/logout', [AdminController::class, 'logout']);

    // account: impostazione password via token (invito/reset) e password dimenticata
    $app->get('/account/imposta-password', [AccountController::class, 'setPasswordForm']);
    $app->post('/account/imposta-password', [AccountController::class, 'setPasswordSubmit']);
    $app->get('/password-dimenticata', [AccountController::class, 'forgotForm']);
    $app->post('/password-dimenticata', [AccountController::class, 'forgotSubmit']);

    // ── Area catalogo (password condivisa) ──────────────────────────
    $app->group('', function (RouteCollectorProxy $group): void {
        $group->get('/catalogo', [CatalogController::class, 'index']);
        $group->get('/export.xlsx', [CatalogController::class, 'export']);
        $group->post('/paese', [PreferenceController::class, 'setCountry']);

        $group->get('/carrello', [CartController::class, 'index']);
        $group->post('/carrello/aggiungi', [CartController::class, 'add']);
        $group->post('/carrello/aggiorna', [CartController::class, 'update']);
        $group->post('/carrello/prendi-tutto', [CartController::class, 'takeAll']);
        $group->post('/carrello/svuota', [CartController::class, 'clearProduct']);
        $group->post('/carrello/rimuovi', [CartController::class, 'remove']);

        $group->get('/richiesta-ordine', [OrderController::class, 'form']);
        $group->post('/richiesta-ordine', [OrderController::class, 'submit']);
        $group->get('/conferma', [OrderController::class, 'confirmation']);

        $group->get('/contatti', [ContactController::class, 'index']);

        // area personale (richiede account: in modalità ospite → redirect login)
        $group->get('/account', [AccountController::class, 'profile']);
        $group->post('/account/profilo', [AccountController::class, 'profileSave']);
        $group->post('/account/password', [AccountController::class, 'passwordSave']);
        $group->post('/account/newsletter', [AccountController::class, 'newsletterSave']);
        $group->get('/account/ordini', [AccountController::class, 'orders']);
        $group->get('/account/ordini/{id:[0-9]+}/ricevuta.pdf', [AccountController::class, 'receiptPdf']);
    })->add(CatalogAuthMiddleware::class);

    // ── Area admin (password dedicata, sessione separata) ───────────
    $app->group('/admin', function (RouteCollectorProxy $group): void {
        $group->get('', [AdminController::class, 'dashboard']);
        $group->get('/richieste', [AdminController::class, 'orders']);
        $group->get('/richieste/{id:[0-9]+}', [AdminController::class, 'orderDetail']);

        // ciclo di vita: conferma (pagamento ricevuto → ricevuta) / annulla
        $group->post('/richieste/{id:[0-9]+}/conferma', [AdminController::class, 'orderConfirm']);
        $group->post('/richieste/{id:[0-9]+}/annulla', [AdminController::class, 'orderCancel']);

        // riallineamento righe (stock cambiato durante l'attesa del bonifico)
        $group->get('/richieste/{id:[0-9]+}/modifica', [AdminController::class, 'orderEdit']);
        $group->post('/richieste/{id:[0-9]+}/modifica', [AdminController::class, 'orderEditSave']);

        // ordine presso GoldenSneakers (API ordini): 3 step di conferma (docs/09)
        $group->get('/richieste/{id:[0-9]+}/dropship', [DropshipController::class, 'prepare']);
        $group->post('/richieste/{id:[0-9]+}/dropship/riepilogo', [DropshipController::class, 'review']);
        $group->post('/richieste/{id:[0-9]+}/dropship/conferma', [DropshipController::class, 'confirm']);
        $group->post('/richieste/{id:[0-9]+}/dropship/invia', [DropshipController::class, 'send']);
        $group->get('/dropship/{id:[0-9]+}', [DropshipController::class, 'detail']);
        // ordini sull'account GoldenSneakers (API ordini, sola lettura)
        $group->get('/ordini-fornitore', [DropshipController::class, 'supplierOrders']);
        $group->get('/ordini-fornitore/{id:[0-9]+}', [DropshipController::class, 'supplierOrder']);
        $group->post('/dropship/{id:[0-9]+}/aggiorna', [DropshipController::class, 'refresh']);
        $group->post('/dropship/{id:[0-9]+}/etichetta', [DropshipController::class, 'uploadLabel']);

        // siti collegati all'API catalogo: un token per sito (docs/10)
        $group->get('/integrazioni', [AdminIntegrationController::class, 'index']);
        $group->post('/integrazioni', [AdminIntegrationController::class, 'create']);
        $group->post('/integrazioni/{id:[0-9]+}', [AdminIntegrationController::class, 'update']);
        $group->post('/integrazioni/{id:[0-9]+}/ruota', [AdminIntegrationController::class, 'rotate']);
        $group->post('/integrazioni/{id:[0-9]+}/chiudi-precedente', [AdminIntegrationController::class, 'revokePrevious']);
        $group->post('/integrazioni/{id:[0-9]+}/stato', [AdminIntegrationController::class, 'toggle']);
        $group->post('/integrazioni/{id:[0-9]+}/elimina', [AdminIntegrationController::class, 'delete']);

        // prova di tutte le email della piattaforma (docs/12)
        $group->get('/prova-email', [AdminEmailTestController::class, 'index']);
        $group->get('/prova-email/dettagli', [AdminEmailTestController::class, 'details']);
        $group->get('/prova-email/messaggio', [AdminEmailTestController::class, 'message']);
        $group->get('/prova-email/allegato', [AdminEmailTestController::class, 'attachment']);
        $group->post('/prova-email/invia', [AdminEmailTestController::class, 'send']);
        $group->post('/prova-email/collegamento', [AdminEmailTestController::class, 'connection']);

        $group->get('/sync', [AdminController::class, 'syncLogs']);
        $group->post('/sync/run', [AdminController::class, 'syncRun']);
        $group->get('/recommended', [AdminController::class, 'recommended']);
        $group->post('/recommended', [AdminController::class, 'recommendedToggle']);

        // prodotti propri: import JSON/CSV nel formato del feed, separati dal feed
        $group->get('/prodotti-propri', [AdminCustomProductController::class, 'index']);
        $group->post('/prodotti-propri/importa', [AdminCustomProductController::class, 'import']);
        $group->post('/prodotti-propri/{id:[0-9]+}/attiva', [AdminCustomProductController::class, 'toggle']);
        $group->post('/prodotti-propri/{id:[0-9]+}/elimina', [AdminCustomProductController::class, 'delete']);
        $group->get('/prodotti-propri/modello.csv', [AdminCustomProductController::class, 'templateCsv']);
        $group->get('/prodotti-propri/modello.json', [AdminCustomProductController::class, 'templateJson']);

        // magazzino: inventario locale, indipendente dal catalogo (docs/06)
        $group->get('/magazzino', [AdminWarehouseController::class, 'index']);
        $group->post('/magazzino', [AdminWarehouseController::class, 'create']);
        $group->get('/magazzino/nuovo', [AdminWarehouseController::class, 'createForm']);
        $group->get('/magazzino/prodotto', [AdminWarehouseController::class, 'lookup']);
        // dal catalogo live al magazzino: elenco, finestra delle taglie, carico
        $group->get('/magazzino/catalogo', [AdminWarehouseController::class, 'catalog']);
        $group->get('/magazzino/catalogo/prodotto', [AdminWarehouseController::class, 'catalogItem']);
        $group->post('/magazzino/catalogo', [AdminWarehouseController::class, 'addFromCatalog']);
        $group->get('/magazzino/movimenti', [AdminWarehouseController::class, 'movements']);
        $group->get('/magazzino/importa', [AdminWarehouseController::class, 'importForm']);
        $group->post('/magazzino/importa', [AdminWarehouseController::class, 'import']);
        $group->get('/magazzino/export.xlsx', [AdminWarehouseController::class, 'export']);
        $group->get('/magazzino/magazzino.csv', [AdminWarehouseController::class, 'csv']);
        $group->post('/magazzino/taglie/{id:[0-9]+}', [AdminWarehouseController::class, 'adjust']);
        $group->get('/magazzino/{id:[0-9]+}/scheda', [AdminWarehouseController::class, 'card']);
        $group->get('/magazzino/{id:[0-9]+}', [AdminWarehouseController::class, 'editForm']);
        $group->post('/magazzino/{id:[0-9]+}', [AdminWarehouseController::class, 'update']);
        $group->post('/magazzino/{id:[0-9]+}/elimina', [AdminWarehouseController::class, 'delete']);

        // richieste di profilo dal sito pubblico: approva (crea account +
        // invito) o rifiuta
        $group->get('/richieste-profilo', [AdminAccountRequestController::class, 'index']);
        $group->post('/richieste-profilo/{id:[0-9]+}/approva', [AdminAccountRequestController::class, 'approve']);
        $group->post('/richieste-profilo/{id:[0-9]+}/rifiuta', [AdminAccountRequestController::class, 'reject']);

        // gestione clienti: account con invito via email
        $group->get('/clienti', [AdminUserController::class, 'index']);
        $group->post('/clienti', [AdminUserController::class, 'create']);
        $group->get('/clienti/export.xlsx', [AdminUserController::class, 'export']);
        $group->post('/clienti/{id:[0-9]+}/invito', [AdminUserController::class, 'sendLink']);
        $group->post('/clienti/{id:[0-9]+}/sconto', [AdminUserController::class, 'saveDiscount']);
        $group->post('/clienti/{id:[0-9]+}/spedizione', [AdminUserController::class, 'saveShipping']);
        $group->post('/clienti/{id:[0-9]+}/attiva', [AdminUserController::class, 'toggleActive']);

        // gestione margini: regole per brand/nome, margine default, aliquote VAT
        $group->get('/margini', [AdminController::class, 'margins']);
        $group->post('/margini/regole', [AdminController::class, 'marginRuleCreate']);
        $group->post('/margini/regole/{id:[0-9]+}/attiva', [AdminController::class, 'marginRuleToggle']);
        $group->post('/margini/regole/{id:[0-9]+}/elimina', [AdminController::class, 'marginRuleDelete']);
        $group->post('/margini/default', [AdminController::class, 'marginDefaultSave']);
        $group->post('/margini/minimi', [AdminController::class, 'priceFloorCreate']);
        $group->post('/margini/minimi/{id:[0-9]+}/attiva', [AdminController::class, 'priceFloorToggle']);
        $group->post('/margini/minimi/{id:[0-9]+}/elimina', [AdminController::class, 'priceFloorDelete']);
        $group->post('/margini/vat/tutte', [AdminController::class, 'vatRatesSaveAll']);
        // azzera/ripristina: i due componenti UX presenti in tutta l'area margini
        $group->post('/margini/regole/azzera', [AdminController::class, 'marginRulesClear']);
        $group->post('/margini/regole/ripristina', [AdminController::class, 'marginRulesRestore']);
        $group->post('/margini/default/ripristina', [AdminController::class, 'marginDefaultRestore']);
        $group->post('/margini/vat/azzera', [AdminController::class, 'vatRatesClear']);
        $group->post('/margini/vat/ripristina', [AdminController::class, 'vatRatesRestore']);

        // ricevuta pro-forma della richiesta (rigenerata dallo snapshot)
        $group->get('/richieste/{id:[0-9]+}/ricevuta.pdf', [AdminController::class, 'receiptPdf']);

        // pro-forma manuali: stessa serie PF delle ricevute degli ordini
        $group->get('/proforma', [AdminProformaController::class, 'index']);
        $group->get('/proforma/nuova', [AdminProformaController::class, 'createForm']);
        $group->post('/proforma', [AdminProformaController::class, 'create']);
        $group->get('/proforma/prodotto', [AdminProformaController::class, 'lookup']);
        $group->get('/proforma/{id:[0-9]+}', [AdminProformaController::class, 'show']);
        $group->get('/proforma/{id:[0-9]+}/modifica', [AdminProformaController::class, 'editForm']);
        $group->post('/proforma/{id:[0-9]+}/modifica', [AdminProformaController::class, 'update']);
        $group->get('/proforma/{id:[0-9]+}/pdf', [AdminProformaController::class, 'pdf']);
        $group->post('/proforma/{id:[0-9]+}/invia', [AdminProformaController::class, 'send']);
        $group->post('/proforma/{id:[0-9]+}/annulla', [AdminProformaController::class, 'cancel']);
        // DDT di pro-forma e richieste d'ordine (docs/06)
        $group->post('/proforma/{id:[0-9]+}/ddt', [AdminTransportDocumentController::class, 'createForReceipt']);
        $group->post('/richieste/{id:[0-9]+}/ddt', [AdminTransportDocumentController::class, 'createForOrder']);
        $group->get('/ddt', [AdminTransportDocumentController::class, 'index']);
        $group->get('/ddt/{id:[0-9]+}/modifica', [AdminTransportDocumentController::class, 'editForm']);
        $group->post('/ddt/{id:[0-9]+}/modifica', [AdminTransportDocumentController::class, 'update']);
        $group->get('/ddt/{id:[0-9]+}/pdf', [AdminTransportDocumentController::class, 'pdf']);
        $group->post('/ddt/{id:[0-9]+}/invia', [AdminTransportDocumentController::class, 'send']);
        $group->post('/ddt/{id:[0-9]+}/annulla', [AdminTransportDocumentController::class, 'cancel']);

        // email libere a indirizzi, clienti e liste (docs/14): stessa coda della newsletter
        $group->get('/email', [AdminMailingController::class, 'index']);
        $group->post('/email', [AdminMailingController::class, 'create']);
        $group->get('/email/nuova', [AdminMailingController::class, 'createForm']);
        $group->get('/email/foglio', [AdminMailingController::class, 'editorPage']);
        $group->post('/email/anteprima', [AdminMailingController::class, 'previewDraft']);
        $group->get('/email/liste/nuova', [AdminMailingController::class, 'listCreateForm']);
        $group->post('/email/liste', [AdminMailingController::class, 'listSave']);
        $group->get('/email/liste/{id:[0-9]+}', [AdminMailingController::class, 'listEditForm']);
        $group->post('/email/liste/{id:[0-9]+}', [AdminMailingController::class, 'listSave']);
        $group->post('/email/liste/{id:[0-9]+}/elimina', [AdminMailingController::class, 'listDelete']);
        $group->get('/email/{id:[0-9]+}', [AdminMailingController::class, 'show']);
        $group->get('/email/{id:[0-9]+}/modifica', [AdminMailingController::class, 'editForm']);
        $group->post('/email/{id:[0-9]+}/modifica', [AdminMailingController::class, 'update']);
        $group->get('/email/{id:[0-9]+}/anteprima', [AdminMailingController::class, 'preview']);
        $group->post('/email/{id:[0-9]+}/prova', [AdminMailingController::class, 'test']);
        $group->post('/email/{id:[0-9]+}/invia', [AdminMailingController::class, 'send']);
        $group->post('/email/{id:[0-9]+}/ferma', [AdminMailingController::class, 'stop']);
        $group->post('/email/{id:[0-9]+}/riprova', [AdminMailingController::class, 'retry']);
        $group->post('/email/{id:[0-9]+}/duplica', [AdminMailingController::class, 'duplicate']);
        $group->post('/email/{id:[0-9]+}/elimina', [AdminMailingController::class, 'delete']);

        // newsletter agli iscritti (docs/11): bozza → anteprima/prova → invio a blocchi dal cron
        $group->get('/newsletter', [AdminNewsletterController::class, 'index']);
        $group->get('/newsletter/nuova', [AdminNewsletterController::class, 'createForm']);
        $group->post('/newsletter', [AdminNewsletterController::class, 'create']);
        $group->get('/newsletter/modelli/{modello:[a-z-]+}', [AdminNewsletterController::class, 'templatePreview']);
        $group->get('/newsletter/prodotti', [AdminNewsletterController::class, 'products']);
        $group->post('/newsletter/invito', [AdminNewsletterController::class, 'invite']);
        $group->post('/newsletter/iscrivi-registrati', [AdminNewsletterController::class, 'enroll']);
        $group->get('/newsletter/{id:[0-9]+}', [AdminNewsletterController::class, 'show']);
        $group->get('/newsletter/{id:[0-9]+}/modifica', [AdminNewsletterController::class, 'editForm']);
        $group->post('/newsletter/{id:[0-9]+}/modifica', [AdminNewsletterController::class, 'update']);
        $group->get('/newsletter/{id:[0-9]+}/anteprima', [AdminNewsletterController::class, 'preview']);
        $group->post('/newsletter/{id:[0-9]+}/prova', [AdminNewsletterController::class, 'test']);
        $group->post('/newsletter/{id:[0-9]+}/invia', [AdminNewsletterController::class, 'send']);
        $group->post('/newsletter/{id:[0-9]+}/ferma', [AdminNewsletterController::class, 'stop']);
        $group->post('/newsletter/{id:[0-9]+}/riprova', [AdminNewsletterController::class, 'retry']);
        $group->post('/newsletter/{id:[0-9]+}/duplica', [AdminNewsletterController::class, 'duplicate']);
        $group->post('/newsletter/{id:[0-9]+}/elimina', [AdminNewsletterController::class, 'delete']);
    })->add(AdminAuthMiddleware::class);
};
