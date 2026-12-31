// Progressive enhancement: il sito funziona anche senza JS (form + redirect).
// Nessun JS inline nei template (CSP: script-src 'self' 'unsafe-eval').
(function () {
    'use strict';

    function formatEur(amount) {
        // useGrouping 'always': in it-IT Intl non raggruppa le cifre sotto
        // 10.000 (1346,40) mentre il server scrive 1.346,40
        return new Intl.NumberFormat('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: 'always' })
            .format(parseFloat(amount) || 0) + ' €';
    }
    // usata anche dalle espressioni Alpine della scheda rapida
    window.scsFormatEur = formatEur;

    // ── Messaggi temporanei (toast) ──────────────────────────────────
    function toast(message, type) {
        var host = document.querySelector('[data-toasts]');
        if (!host) return;
        var el = document.createElement('div');
        el.className = 'scs-toast pointer-events-auto rounded-xl px-4 py-2.5 text-sm font-semibold shadow-lg ' +
            (type === 'error' ? 'bg-red-600 text-white' : 'bg-neutral-900 text-white');
        el.textContent = message;
        host.appendChild(el);
        setTimeout(function () {
            el.style.transition = 'opacity .25s, transform .25s';
            el.style.opacity = '0';
            el.style.transform = 'translateY(8px)';
            setTimeout(function () { el.remove(); }, 260);
        }, 2600);
    }
    window.scsToast = toast;

    function csrfToken() {
        var input = document.querySelector('input[name="_csrf"]');
        return input ? input.value : '';
    }

    // ── Pro-forma manuale (/admin/proforma): righe dinamiche + ricerca SKU ──
    // Registrato su alpine:init: nel layout app.js è caricato PRIMA di Alpine.
    // I totali qui sono solo un'anteprima: quelli veri (e l'IVA) li calcola il
    // server. Gli importi si leggono come lato server: "89,90", "1.234,56", "89.90".
    function parseAmount(value) {
        var v = String(value || '').replace(/[€\s ]/g, '');
        var comma = v.lastIndexOf(',');
        var dot = v.lastIndexOf('.');
        v = comma !== -1 && (dot === -1 || comma > dot)
            ? v.replace(/\./g, '').replace(',', '.')
            : v.replace(/,/g, '');
        var n = parseFloat(v);
        return isNaN(n) ? 0 : n;
    }

    // Sconto in centesimi su una base in centesimi, come Discount::cents() lato
    // server; mai oltre la base (lì il server risponde con un errore).
    function discountCents(type, value, baseCents) {
        var v = parseAmount(String(value || '').replace('%', ''));
        if (v <= 0 || (type !== 'percent' && type !== 'amount')) return 0;
        var cents = type === 'percent' ? Math.round(baseCents * Math.min(v, 100) / 100) : Math.round(v * 100);
        return Math.min(cents, baseCents);
    }

    document.addEventListener('alpine:init', function () {
        var uid = 0;

        // Modifica di una richiesta d'ordine: quantità, sconti e margine dal vivo
        window.Alpine.data('orderEdit', function () {
            return {
                rows: [],
                discount: { type: 'none', value: '' },
                vatRate: 0,
                shippingFee: 0,
                shippingFreeFrom: 0,
                init: function () {
                    this.rows = JSON.parse(this.$el.getAttribute('data-rows') || '[]');
                    this.discount = JSON.parse(this.$el.getAttribute('data-discount') || '{}');
                    this.vatRate = parseFloat(this.$el.getAttribute('data-vat-rate')) || 0;
                    this.shippingFee = this.cents(this.$el.getAttribute('data-shipping-fee'));
                    this.shippingFreeFrom = parseInt(this.$el.getAttribute('data-shipping-free-from'), 10) || 0;
                },
                cents: function (amount) { return Math.round((parseFloat(amount) || 0) * 100); },
                qty: function (row) { return Math.max(0, parseInt(row.qty, 10) || 0); },
                unit: function (row) {
                    var list = this.cents(row.list_price);
                    return list - discountCents(row.type, row.value, list);
                },
                subtotal: function (row) { return this.unit(row) * this.qty(row); },
                sum: function (fn) {
                    return this.rows.reduce(function (total, row) { return total + fn(row); }, 0);
                },
                get items() { return this.sum(this.qty); },
                get goods() { var self = this; return this.sum(function (row) { return self.subtotal(row); }); },
                get totalDiscount() { return discountCents(this.discount.type, this.discount.value, this.goods); },
                get shipping() { return this.items >= this.shippingFreeFrom ? 0 : this.shippingFee; },
                get net() { return this.goods - this.totalDiscount + this.shipping; },
                get vat() { return Math.round(this.net * this.vatRate / 100); },
                get margin() {
                    var self = this;
                    return this.goods - this.totalDiscount - this.sum(function (row) { return self.cents(row.cost) * self.qty(row); });
                },
                eur: formatEur
            };
        });

        window.Alpine.data('proformaLines', function () {
            return {
                lines: [],
                shipping: '',
                // IVA: 'auto' la calcola il server (paese + P.IVA); 'zero' e
                // 'custom' sono forzate dall'admin e l'anteprima le mostra
                vatMode: 'auto',
                vatCustomRate: '',
                // sconto sul totale merce, prima dell'IVA (come il server)
                discountType: 'none',
                discountValue: '',
                lookupError: '',
                stockText: '',
                init: function () {
                    var initial = [];
                    try {
                        initial = JSON.parse(this.$el.getAttribute('data-lines') || '[]');
                    } catch (e) {
                        initial = [];
                    }
                    this.shipping = this.$el.getAttribute('data-shipping') || '';
                    this.vatMode = this.$el.getAttribute('data-vat-mode') || 'auto';
                    this.vatCustomRate = this.$el.getAttribute('data-vat-custom-rate') || '';
                    this.discountType = this.$el.getAttribute('data-discount-type') || 'none';
                    this.discountValue = this.$el.getAttribute('data-discount-value') || '';
                    this.lookupError = this.$el.getAttribute('data-lookup-error') || '';
                    this.stockText = this.$el.getAttribute('data-stock-text') || '';
                    for (var i = 0; i < initial.length; i++) this.lines.push(this.blank(initial[i]));
                    if (!this.lines.length) this.add();
                },
                blank: function (line) {
                    line = line || {};
                    return {
                        key: ++uid,
                        sku: line.sku || '', name: line.name || '', size_eu: line.size_eu || '',
                        size_us: line.size_us || '', barcode: line.barcode || '',
                        qty: line.qty || '1', unit_price: line.unit_price || '',
                        discount_type: line.discount_type || 'percent', discount_value: line.discount_value || '',
                        sizes: [], state: '', message: ''
                    };
                },
                add: function () {
                    this.lines.push(this.blank());
                },
                remove: function (index) {
                    this.lines.splice(index, 1);
                    if (!this.lines.length) this.add();
                },
                filled: function (line) {
                    return line.name !== '' || line.sku !== '' || line.unit_price !== '';
                },
                subtotal: function (line) {
                    var list = Math.round(parseAmount(line.unit_price) * 100);
                    return (parseInt(line.qty, 10) || 0) * (list - discountCents(line.discount_type, line.discount_value, list)) / 100;
                },
                get items() {
                    var self = this;
                    return this.lines.reduce(function (sum, l) { return sum + (self.filled(l) ? (parseInt(l.qty, 10) || 0) : 0); }, 0);
                },
                get net() {
                    var self = this;
                    return this.lines.reduce(function (sum, l) { return sum + (self.filled(l) ? self.subtotal(l) : 0); }, 0);
                },
                get discount() {
                    return discountCents(this.discountType, this.discountValue, Math.round(this.net * 100)) / 100;
                },
                get total() {
                    return this.net - this.discount + parseAmount(this.shipping);
                },
                get vatRate() {
                    return this.vatMode === 'custom' ? parseAmount(String(this.vatCustomRate).replace('%', '')) : 0;
                },
                // stesso arrotondamento del server: IVA sui centesimi dell'imponibile
                get vatAmount() {
                    return Math.round(Math.round(this.total * 100) * this.vatRate / 100) / 100;
                },
                rateLabel: function (rate) {
                    return String(Math.round(rate * 100) / 100).replace('.', ',');
                },
                eur: formatEur,
                stock: function (n) {
                    return this.stockText.replace(':n', n);
                },
                // lo SKU cambiato invalida taglie e barcode presi dal catalogo
                skuChanged: function (line) {
                    line.sizes = [];
                    line.barcode = '';
                    line.state = '';
                    line.message = '';
                },
                lookup: function (line) {
                    var sku = (line.sku || '').trim();
                    var self = this;
                    if (!sku || line.state === 'loading') return;
                    line.state = 'loading';
                    line.message = '';
                    fetch('/admin/proforma/prodotto?sku=' + encodeURIComponent(sku), {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin'
                    })
                        .then(function (res) { return res.json(); })
                        .then(function (data) {
                            if (!data || !data.ok) {
                                line.state = 'error';
                                line.message = (data && data.error) || self.lookupError;
                                line.sizes = [];
                                return;
                            }
                            var product = data.product;
                            line.sku = product.sku;
                            line.name = product.name;
                            line.sizes = product.sizes || [];
                            line.state = 'ok';
                            // taglia già scritta o unica: si sceglie da sola
                            var match = -1;
                            for (var i = 0; i < line.sizes.length; i++) {
                                if (line.size_eu !== '' && line.sizes[i].size_eu === line.size_eu) match = i;
                            }
                            if (match === -1 && line.sizes.length === 1) match = 0;
                            if (match !== -1) self.pick(line, match);
                        })
                        .catch(function () {
                            line.state = 'error';
                            line.message = self.lookupError;
                        });
                },
                pick: function (line, index) {
                    var size = line.sizes[parseInt(index, 10)];
                    if (!size) return;
                    line.size_eu = size.size_eu;
                    line.size_us = size.size_us;
                    line.barcode = size.barcode;
                    var price = parseFloat(size.price);
                    line.unit_price = isNaN(price) ? '' : price.toFixed(2).replace('.', ',');
                }
            };
        });

        // ── Magazzino (/admin/magazzino) ─────────────────────────────────
        // Modulo articolo: taglie come righe dinamiche e dati compilati dallo SKU.
        window.Alpine.data('warehouseForm', function () {
            return {
                form: {},
                lines: [],
                loading: false,
                failed: false,
                message: '',
                init: function () {
                    var self = this;
                    this.form = JSON.parse(this.$el.getAttribute('data-form'));
                    this.lines = JSON.parse(this.$el.getAttribute('data-lines')).map(function (l) { return self.line(l); });
                    if (!this.lines.length) this.lines.push(this.line());
                    this.doneText = this.$el.getAttribute('data-done');
                    this.errorText = this.$el.getAttribute('data-error');
                },
                line: function (l) {
                    l = l || {};
                    return {
                        key: ++uid, size_eu: l.size_eu || '', size_us: l.size_us || '', barcode: l.barcode || '',
                        qty: l.qty || '', cost: l.cost || '', price: l.price || '',
                        size_was: l.size_was || '', qty_was: l.qty_was || ''
                    };
                },
                get pairs() {
                    return this.lines.reduce(function (sum, l) { return sum + (l.size_eu.trim() ? parseInt(l.qty, 10) || 0 : 0); }, 0);
                },
                add: function () {
                    var last = this.lines[this.lines.length - 1] || {};
                    this.lines.push(this.line({ cost: last.cost, price: last.price }));
                    var root = this.$root;
                    this.$nextTick(function () {
                        var rows = root.querySelectorAll('[data-line]');
                        rows[rows.length - 1].querySelector('input').focus();
                    });
                },
                // quantità scritta su una riga senza costo né prezzo: valgono quelli della riga sopra
                copyPrices: function (index) {
                    var line = this.lines[index];
                    if (!parseInt(line.qty, 10) || line.cost || line.price) return;
                    for (var i = index - 1; i >= 0; i--) {
                        if (!this.lines[i].cost && !this.lines[i].price) continue;
                        line.cost = this.lines[i].cost;
                        line.price = this.lines[i].price;
                        return;
                    }
                },
                remove: function (index) {
                    this.lines.splice(index, 1);
                    if (!this.lines.length) this.lines.push(this.line());
                },
                lookup: function () {
                    var self = this;
                    var sku = this.form.sku.trim();
                    if (!sku || this.loading) return;
                    this.loading = true;
                    fetch('/admin/magazzino/prodotto?sku=' + encodeURIComponent(sku), {
                        headers: { 'Accept': 'application/json' }, credentials: 'same-origin'
                    })
                        .then(function (res) { return res.json(); })
                        .catch(function () { return { ok: false, error: self.errorText }; })
                        .then(function (data) {
                            self.loading = false;
                            self.failed = !data.ok;
                            self.message = data.ok ? self.doneText : data.error;
                            if (!data.ok) return;
                            ['sku', 'name', 'brand', 'image_url', 'size_category'].forEach(function (key) {
                                self.form[key] = data.product[key] || self.form[key];
                            });
                            // si aggiungono le taglie mancanti: quelle già scritte restano
                            var kept = self.lines.filter(function (l) { return l.size_eu.trim() || l.qty; });
                            data.product.sizes.forEach(function (s) {
                                var same = kept.filter(function (l) { return l.size_eu.trim() === s.size_eu; })[0];
                                if (!same) kept.push(self.line(s));
                                else {
                                    same.size_us = same.size_us || s.size_us;
                                    same.barcode = same.barcode || s.barcode;
                                }
                            });
                            self.lines = kept.length ? kept : [self.line()];
                        });
                }
            };
        });

        function showWarehouseStats(stats) {
            Object.keys(stats || {}).forEach(function (key) {
                var el = document.querySelector('[data-warehouse-stat="' + key + '"]');
                if (el) el.textContent = /_value$/.test(key) ? formatEur(stats[key]) : stats[key];
            });
        }

        // Ridisegna la card di un articolo, se è in pagina.
        function refreshWarehouseCard(id, focus) {
            if (!document.querySelector('[data-warehouse-card="' + id + '"]')) return Promise.resolve();
            return fetch('/admin/magazzino/' + id + '/scheda', { credentials: 'same-origin' })
                .then(function (res) { return res.ok ? res.text() : ''; })
                .then(function (html) {
                    var card = document.querySelector('[data-warehouse-card="' + id + '"]');
                    var holder = document.createElement('div');
                    holder.innerHTML = html;
                    var fresh = holder.firstElementChild;
                    if (!card || !fresh) return;
                    fresh.classList.remove('scs-reveal');
                    card.replaceWith(fresh);
                    if (focus) fresh.querySelector('[data-warehouse-open]').focus({ preventScroll: true });
                })
                .catch(function () { /* la card si aggiorna al prossimo caricamento */ });
        }

        // «Aggiungi al magazzino» da un prodotto del catalogo live: si scelgono
        // le quantità come nel catalogo e si carica tutto in una volta.
        window.Alpine.data('warehouseAdd', function () {
            return {
                item: null,
                cost: '',
                price: '',
                saving: false,
                loading: false,
                open: function (detail) {
                    var self = this;
                    if (this.loading) return;
                    this.loading = true;
                    this.opener = detail.opener;
                    var errorText = this.$root.getAttribute('data-error');
                    fetch('/admin/magazzino/catalogo/prodotto?sku=' + encodeURIComponent(detail.sku), {
                        headers: { 'Accept': 'application/json' }, credentials: 'same-origin'
                    })
                        .then(function (res) { return res.json(); })
                        .catch(function () { return { ok: false, error: errorText }; })
                        .then(function (data) {
                            self.loading = false;
                            if (!data.ok) return toast(data.error, 'error');
                            data.product.sizes.forEach(function (s) { s.qty = 0; });
                            self.cost = self.price = '';
                            self.item = data.product;
                            setTimeout(function () { self.$refs.panel.focus({ preventScroll: true }); }, 60);
                        });
                },
                get count() {
                    return this.item ? this.item.sizes.reduce(function (sum, s) { return sum + s.qty; }, 0) : 0;
                },
                save: function () {
                    var self = this;
                    if (this.saving || !this.count) return;
                    this.saving = true;
                    var item = this.item;
                    var body = new URLSearchParams({ _csrf: csrfToken(), sku: item.sku, cost: this.cost, price: this.price });
                    item.sizes.filter(function (s) { return s.qty > 0; }).forEach(function (s, i) {
                        body.append('lines[' + i + '][size_eu]', s.size_eu);
                        body.append('lines[' + i + '][qty]', s.qty);
                    });
                    fetch('/admin/magazzino/catalogo', {
                        method: 'POST', headers: { 'Accept': 'application/json' }, credentials: 'same-origin', body: body
                    })
                        .then(function (res) { return res.json(); })
                        .catch(function () { return { ok: false, error: self.$root.getAttribute('data-error') }; })
                        .then(function (data) {
                            self.saving = false;
                            if (!data.ok) return toast(data.error, 'error');
                            self.item = null;
                            toast(data.message);
                            showWarehouseStats(data.stats);
                            document.querySelectorAll('[data-warehouse-owned]').forEach(function (badge) {
                                if (badge.getAttribute('data-warehouse-owned') !== item.sku) return;
                                badge.textContent = badge.getAttribute('data-label').replace(':n', data.pairs);
                                badge.classList.remove('hidden');
                            });
                            refreshWarehouseCard(data.product_id, false);
                            if (self.opener && self.opener.isConnected) self.opener.focus({ preventScroll: true });
                        });
                }
            };
        });

        // Scheda rapida: ogni variazione parte subito, una alla volta e in ordine.
        window.Alpine.data('warehouseSheet', function () {
            return {
                item: null,
                highlighted: null,
                queue: Promise.resolve(),
                init: function () {
                    this.errorText = this.$el.getAttribute('data-error');
                    var barcode = (this.$el.getAttribute('data-barcode') || '').replace(/^0+/, '');
                    var card = barcode && document.querySelector('[data-warehouse-card]');
                    if (!card) return;
                    var self = this;
                    this.$nextTick(function () { self.show(card, barcode); });
                },
                show: function (card, barcode) {
                    var item = JSON.parse(card.getAttribute('data-item'));
                    item.sizes.forEach(function (s) { s.pending = 0; s.saved = s.quantity; });
                    var match = barcode && item.sizes.filter(function (s) { return s.barcode.replace(/^0+/, '') === barcode; })[0];
                    this.highlighted = match ? match.id : null;
                    this.opener = card.querySelector('[data-warehouse-open]');
                    this.changed = false;
                    this.item = item;
                    var self = this;
                    setTimeout(function () { if (self.$refs.panel) self.$refs.panel.focus({ preventScroll: true }); }, 60);
                },
                get total() {
                    return this.item ? this.item.sizes.reduce(function (sum, s) { return sum + s.quantity; }, 0) : 0;
                },
                step: function (size, delta) {
                    if (size.quantity + delta < 0) return;
                    size.quantity += delta;
                    this.save(size, { delta: delta });
                },
                count: function (size, input) {
                    var quantity = parseInt(input.value, 10);
                    if (isNaN(quantity) || quantity < 0 || quantity > 100000) {
                        input.value = size.quantity;
                        return;
                    }
                    if (quantity === size.quantity) return;
                    size.quantity = quantity;
                    this.save(size, { quantity: quantity });
                },
                save: function (size, change) {
                    var self = this;
                    size.pending++;
                    this.changed = true;
                    this.queue = this.queue.then(function () {
                        return fetch('/admin/magazzino/taglie/' + size.id, {
                            method: 'POST',
                            headers: { 'Accept': 'application/json' },
                            credentials: 'same-origin',
                            body: new URLSearchParams(Object.assign({ _csrf: csrfToken() }, change))
                        })
                            .then(function (res) { return res.json(); })
                            .catch(function () { return { ok: false, error: self.errorText }; })
                            .then(function (data) {
                                size.pending--;
                                if (!data.ok) toast(data.error || self.errorText, 'error');
                                // il valore del server vale quando non ci sono altri tocchi in coda
                                if (typeof data.quantity === 'number') size.saved = data.quantity;
                                if (!size.pending) size.quantity = size.saved;
                                showWarehouseStats(data.stats);
                            });
                    });
                },
                // altre taglie dello stesso SKU, prese dal catalogo live
                more: function () {
                    var sku = this.item.sku;
                    this.close();
                    this.queue.then(function () {
                        window.dispatchEvent(new CustomEvent('warehouse-add', { detail: { sku: sku } }));
                    });
                },
                close: function () {
                    if (!this.item) return;
                    var id = this.item.id;
                    var opener = this.opener;
                    this.item = null;
                    if (!this.changed) {
                        if (opener) opener.focus({ preventScroll: true });
                        return;
                    }
                    this.queue = this.queue.then(function () {
                        return refreshWarehouseCard(id, true);
                    });
                }
            };
        });

        // ── Newsletter (/admin/newsletter): editor del testo ──────────────
        // Bottoni sopra la textarea che scrivono le stesse "regole" che il
        // server converte in HTML (**grassetto**, "# titolo", "- elenco", {nome}).
        window.Alpine.data('newsletterText', function () {
            return {
                surround: function (marker) {
                    var ta = this.$refs.text;
                    var start = ta.selectionStart, end = ta.selectionEnd;
                    var selected = ta.value.slice(start, end) || 'testo';
                    ta.setRangeText(marker + selected + marker, start, end, 'select');
                    ta.focus();
                },
                linePrefix: function (prefix) {
                    var ta = this.$refs.text;
                    var start = ta.value.lastIndexOf('\n', ta.selectionStart - 1) + 1;
                    ta.setRangeText(prefix, start, start, 'end');
                    ta.focus();
                },
                insert: function (text) {
                    var ta = this.$refs.text;
                    ta.setRangeText(text, ta.selectionStart, ta.selectionEnd, 'end');
                    ta.focus();
                }
            };
        });

        // Prodotti in evidenza: ricerca per nome/SKU/brand e schede da
        // aggiungere/togliere. Il valore inviato è il campo nascosto con gli SKU.
        window.Alpine.data('newsletterProducts', function () {
            return {
                q: '',
                results: [],
                selected: [],
                max: 6,
                loading: false,
                searched: false,
                timer: null,
                init: function () {
                    try {
                        this.selected = JSON.parse(this.$el.getAttribute('data-initial') || '[]');
                    } catch (e) {
                        this.selected = [];
                    }
                    this.max = parseInt(this.$el.getAttribute('data-max'), 10) || 6;
                },
                get skus() {
                    return this.selected.map(function (p) { return p.sku; }).join('\n');
                },
                has: function (sku) {
                    return this.selected.some(function (p) { return p.sku === sku; });
                },
                search: function () {
                    var self = this;
                    clearTimeout(this.timer);
                    var q = this.q.trim();
                    if (q.length < 2) {
                        this.results = [];
                        this.searched = false;
                        return;
                    }
                    this.timer = setTimeout(function () {
                        self.loading = true;
                        fetch('/admin/newsletter/prodotti?q=' + encodeURIComponent(q), {
                            headers: { 'Accept': 'application/json' },
                            credentials: 'same-origin'
                        })
                            .then(function (res) { return res.json(); })
                            .then(function (data) {
                                self.results = (data && data.products) || [];
                                self.searched = true;
                            })
                            .catch(function () { self.results = []; })
                            .then(function () { self.loading = false; });
                    }, 250);
                },
                add: function (product) {
                    if (this.has(product.sku) || this.selected.length >= this.max) return;
                    this.selected.push(product);
                },
                remove: function (index) {
                    this.selected.splice(index, 1);
                }
            };
        });

        // Prova email (/admin/prova-email): anteprima dell'email scelta e
        // invio di prova. Ogni coppia email/indirizzo è una richiesta a sé:
        // nessun tetto ai destinatari e un errore non ferma le altre.
        window.Alpine.data('emailTest', function () {
            var STORAGE = 'scs-email-test-recipients';
            return {
                types: {},
                texts: {},
                current: '',
                selected: [],
                record: { order: '', proforma: '', ddt: '', user: '', signup: '', newsletter: '' },
                locale: '',
                name: '',
                country: 'IT',
                pairs: 10,
                view: 'desktop',
                details: {},
                loading: false,
                previewError: '',
                previewId: 0,
                recipients: '',
                prefix: true,
                busy: false,
                stopping: false,
                stopped: false,
                finished: false,
                sent: 0,
                done: 0,
                total: 0,
                failures: [],
                problem: '',
                checking: false,
                serverMessage: '',
                serverOk: false,
                init: function () {
                    this.types = JSON.parse(this.$el.getAttribute('data-types'));
                    this.texts = JSON.parse(this.$el.getAttribute('data-texts'));
                    this.recipients = this.$el.getAttribute('data-recipients') || '';
                    try {
                        this.recipients = window.localStorage.getItem(STORAGE) || this.recipients;
                    } catch (e) { /* memoria del browser non disponibile */ }
                    var first = Object.keys(this.types)[0];
                    this.current = first;
                    this.selected = [first];
                    var self = this;
                    window.addEventListener('beforeunload', function (e) {
                        if (self.busy) e.preventDefault();
                    });
                    this.$nextTick(function () { self.refresh(); });
                },
                text: function (key, params) {
                    var out = this.texts[key] || '';
                    Object.keys(params || {}).forEach(function (k) {
                        out = out.split(':' + k).join(params[k]);
                    });
                    return out;
                },
                // il campo serve a questa email? coi dati veri conta solo la newsletter (il nome)
                uses: function (field) {
                    var type = this.types[this.current];
                    if (!type || type.fields.indexOf(field) === -1) return false;
                    return type.source === 'newsletter' || !type.source || !this.record[type.source];
                },
                params: function (type) {
                    var source = this.types[type].source;
                    return new URLSearchParams({
                        tipo: type,
                        record: source ? this.record[source] : '',
                        lingua: this.locale,
                        nome: this.name,
                        paese: this.country,
                        paia: this.pairs
                    });
                },
                url: function (action) {
                    return this.current ? '/admin/prova-email/' + action + '?' + this.params(this.current) : '#';
                },
                show: function (type) {
                    // la spunta segue l'email aperta finché se ne prova una sola
                    if (!this.busy && this.selected.length === 1 && this.selected[0] === this.current) {
                        this.selected = [type];
                    }
                    this.current = type;
                    this.refresh();
                },
                selectAll: function (on) {
                    if (!this.busy) this.selected = on ? Object.keys(this.types) : [];
                },
                refresh: function () {
                    var self = this;
                    var id = ++this.previewId;
                    this.loading = true;
                    this.previewError = '';
                    // replace e non src: il tasto Indietro non deve ripassare le anteprime
                    this.$refs.frame.contentWindow.location.replace(this.url('messaggio'));
                    fetch(this.url('dettagli'), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                        .then(function (res) { return res.json(); })
                        .then(function (data) {
                            if (id !== self.previewId) return;
                            self.details = data.error ? {} : data;
                            self.previewError = data.error || '';
                        })
                        .catch(function () {
                            if (id !== self.previewId) return;
                            self.details = {};
                            self.previewError = self.text('network_error');
                        });
                },
                addresses: function () {
                    var seen = {};
                    return this.recipients.split(/[,;\s]+/).filter(function (email) {
                        var key = email.toLowerCase();
                        if (!email || seen[key]) return false;
                        seen[key] = true;
                        return true;
                    });
                },
                get sendLabel() {
                    if (this.busy) return this.text('sending', { done: this.done, total: this.total });
                    var count = this.selected.length * this.addresses().length;
                    return count === 1 ? this.text('send_one') : this.text('send_many', { count: count });
                },
                send: function () {
                    if (this.busy) return;
                    var emails = this.addresses();
                    var invalid = emails.filter(function (e) { return !/^[^@]+@[^@]+\.[^@.]+$/.test(e); });
                    this.finished = false;
                    this.problem = '';
                    if (!this.selected.length) this.problem = this.text('none_selected');
                    else if (!emails.length) this.problem = this.text('no_recipients');
                    else if (invalid.length) this.problem = this.text('invalid', { emails: invalid.join(', ') });
                    if (this.problem) return;
                    try { window.localStorage.setItem(STORAGE, emails.join(', ')); } catch (e) { /* non si ricorda */ }

                    // nell'ordine dell'elenco, non in quello delle spunte
                    var self = this, queue = [];
                    Object.keys(this.types).forEach(function (type) {
                        if (self.selected.indexOf(type) === -1) return;
                        emails.forEach(function (email) { queue.push({ type: type, email: email }); });
                    });
                    this.run(queue);
                },
                retry: function () {
                    if (!this.busy) this.run(this.failures.map(function (f) { return { type: f.type, email: f.email }; }));
                },
                run: function (queue) {
                    var self = this;
                    this.busy = true;
                    this.stopping = this.stopped = this.finished = false;
                    this.sent = this.done = 0;
                    this.total = queue.length;
                    this.failures = [];
                    var next = function () {
                        if (!queue.length || self.stopping) {
                            self.stopped = queue.length > 0;
                            self.busy = false;
                            self.finished = true;
                            return;
                        }
                        var item = queue.shift();
                        var body = self.params(item.type);
                        body.set('_csrf', csrfToken());
                        body.set('email', item.email);
                        body.set('prefisso', self.prefix ? '1' : '0');
                        fetch('/admin/prova-email/invia', { method: 'POST', body: body, credentials: 'same-origin' })
                            .then(function (res) { return res.json(); })
                            .catch(function () { return { ok: false, error: self.text('network_error') }; })
                            .then(function (data) {
                                if (data.ok) self.sent++;
                                else self.failures.push({ type: item.type, email: item.email, error: data.error });
                                self.done++;
                                next();
                            });
                    };
                    next();
                },
                checkServer: function () {
                    var self = this;
                    this.checking = true;
                    this.serverMessage = '';
                    fetch('/admin/prova-email/collegamento', {
                        method: 'POST', body: new URLSearchParams({ _csrf: csrfToken() }), credentials: 'same-origin'
                    })
                        .then(function (res) { return res.json(); })
                        .catch(function () { return { ok: false, message: self.text('network_error') }; })
                        .then(function (data) {
                            self.serverOk = data.ok;
                            self.serverMessage = data.message;
                            self.checking = false;
                        });
                }
            };
        });

        // ── Email libere (/admin/email, docs/14) ─────────────────────────
        // Clienti da un attributo data-customers, con ricerca su tutte le
        // parole scritte (nome, azienda, email).
        function readCustomers(el) {
            return JSON.parse(el.getAttribute('data-customers') || '[]').map(function (c) {
                c.haystack = (c.name + ' ' + c.company + ' ' + c.email).toLowerCase();
                return c;
            });
        }
        function searchCustomers(customers, query) {
            var words = query.toLowerCase().split(/\s+/).filter(Boolean);
            return customers.filter(function (c) {
                return words.every(function (w) { return c.haystack.indexOf(w) !== -1; });
            });
        }
        function escapeHtml(text) {
            return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
        // "sito.it/pagina" → https://…; null se non è un indirizzo utilizzabile
        function linkAddress(value) {
            var url = String(value || '').trim();
            if (/^(https?:\/\/[^\s]+|mailto:[^\s]+|tel:[^\s]+|\/(?!\/)[^\s]*|\{disiscrizione\})$/i.test(url)) return url;
            if (/^[^\s@:\/]+@[^\s@]+\.[^\s@]+$/.test(url)) return 'mailto:' + url;
            return /^[a-z0-9-]+(\.[a-z0-9-]+)+(\/[^\s]*)?$/i.test(url) ? 'https://' + url : null;
        }
        // Testo incollato da Word, siti o altre email: restano struttura, link e
        // immagini online, non i loro stili.
        function cleanPasted(html) {
            var allowed = { P: 1, BR: 1, B: 1, STRONG: 1, I: 1, EM: 1, U: 1, A: 1, UL: 1, OL: 1, LI: 1, H1: 1, H2: 1, H3: 1, IMG: 1, HR: 1 };
            var walk = function (node) {
                if (node.nodeType === 3) return escapeHtml(node.nodeValue.replace(/\s+/g, ' '));
                if (node.nodeType !== 1 || /^(STYLE|SCRIPT|TITLE|META|LINK)$/.test(node.tagName)) return '';
                var inner = Array.prototype.map.call(node.childNodes, walk).join('');
                var tag = node.tagName;
                if (tag === 'IMG') {
                    var src = node.getAttribute('src') || '';
                    return /^https:\/\//i.test(src) ? '<img src="' + escapeHtml(src) + '" alt="' + escapeHtml(node.getAttribute('alt') || '') + '">' : '';
                }
                if (tag === 'BR' || tag === 'HR') return '<' + tag.toLowerCase() + '>';
                if (tag === 'A') {
                    var href = linkAddress(node.getAttribute('href'));
                    return href ? '<a href="' + escapeHtml(href) + '">' + inner + '</a>' : inner;
                }
                if (allowed[tag]) return '<' + tag.toLowerCase() + '>' + inner + '</' + tag.toLowerCase() + '>';
                // un contenitore senza altri blocchi dentro è un paragrafo
                return /^(DIV|TR|BLOCKQUOTE|H4|H5|H6)$/.test(tag) && inner.trim() && !/<(p|ul|ol|h[1-3])\b/.test(inner) ? '<p>' + inner + '</p>' : inner;
            };
            return walk(new DOMParser().parseFromString(html, 'text/html').body);
        }

        window.Alpine.data('mailForm', function () {
            var LIMIT = 100;
            return {
                html: '',
                layout: 'brand',
                purpose: '',
                mode: 'visual',
                view: 'desktop',
                switched: false,
                panel: '',
                panelText: '',
                panelUrl: '',
                panelAlt: '',
                panelError: false,
                needsText: false,
                range: null,
                customers: [],
                chosen: {},
                q: '',
                only: '',
                dirty: false,
                init: function () {
                    var self = this;
                    this.html = this.$refs.code.value;
                    this.layout = this.$el.getAttribute('data-layout');
                    this.purpose = this.$el.getAttribute('data-purpose');
                    this.customers = readCustomers(this.$el);
                    this.$el.getAttribute('data-chosen').split(',').filter(Boolean).forEach(function (id) { self.chosen[id] = true; });
                    if (this.layout === 'html') this.mode = 'code';
                    this.$refs.canvas.addEventListener('load', function () { self.setupCanvas(); });
                    this.$refs.canvas.src = '/admin/email/foglio';
                    this.$watch('layout', function (layout) {
                        self.dirty = true;
                        if (layout === 'html' && self.mode === 'visual') self.setMode('code');
                        if (self.mode === 'preview') self.loadPreview();
                    });
                    this.$watch('purpose', function () { if (self.mode === 'preview') self.loadPreview(); });
                    this.$el.addEventListener('input', function () { self.dirty = true; });
                    this.$el.addEventListener('submit', function () { self.dirty = false; });
                    window.addEventListener('beforeunload', function (e) { if (self.dirty) e.preventDefault(); });
                },

                // ── editor visuale: il foglio è un iframe con la grafica vera
                sheet: function () {
                    var doc = this.$refs.canvas.contentDocument;
                    return doc ? doc.getElementById('editor') : null;
                },
                setupCanvas: function () {
                    var self = this, region = this.sheet();
                    if (!region) return;
                    var doc = region.ownerDocument;
                    region.setAttribute('aria-label', this.$refs.canvas.title);
                    region.innerHTML = this.html;
                    doc.execCommand('defaultParagraphSeparator', false, 'p');
                    region.addEventListener('input', function () { self.sync(); });
                    region.addEventListener('paste', function (e) {
                        var html = e.clipboardData && e.clipboardData.getData('text/html');
                        if (!html) return; // testo semplice: ci pensa il browser
                        e.preventDefault();
                        doc.execCommand('insertHTML', false, cleanPasted(html));
                    });
                    // i link del foglio si modificano, non si aprono
                    doc.addEventListener('click', function (e) {
                        if (e.target.closest && e.target.closest('a')) e.preventDefault();
                    });
                },
                sync: function () {
                    this.html = this.sheet().innerHTML;
                    this.dirty = true;
                },
                exec: function (command, value, css) {
                    var region = this.sheet();
                    if (!region) return;
                    var doc = region.ownerDocument;
                    region.focus();
                    if (this.range) {
                        var selection = doc.getSelection();
                        selection.removeAllRanges();
                        selection.addRange(this.range);
                        this.range = null;
                    }
                    doc.execCommand('styleWithCSS', false, !!css);
                    doc.execCommand(command, false, value || null);
                    if (/List$/.test(command)) this.unwrapLists(region);
                    this.sync();
                },
                // Chrome crea l'elenco dentro il paragrafo (<p><ul>), che non è
                // HTML valido: si toglie il paragrafo, il cursore resta dov'era
                unwrapLists: function (region) {
                    var selection = region.ownerDocument.getSelection();
                    var node = selection.anchorNode, offset = selection.anchorOffset;
                    region.querySelectorAll('p > ul, p > ol').forEach(function (list) {
                        var p = list.parentNode;
                        while (p.firstChild) p.parentNode.insertBefore(p.firstChild, p);
                        p.remove();
                    });
                    if (node && region.contains(node)) selection.collapse(node, offset);
                },
                // Un blocco dopo quello in cui sta il cursore, col cursore sotto.
                // Non insertHTML: con le tabelle Chrome ne rompe la struttura.
                insertBlock: function (html) {
                    var region = this.sheet(), doc = region.ownerDocument;
                    var block = this.range ? this.range.endContainer : region.lastChild;
                    while (block && block !== region && block.parentNode !== region) block = block.parentNode;
                    var next = block && block !== region ? block.nextSibling : null;
                    var holder = doc.createElement('div');
                    holder.innerHTML = html;
                    var last = holder.lastChild;
                    while (holder.firstChild) region.insertBefore(holder.firstChild, next);
                    // il paragrafo vuoto in cui si era resterebbe come spazio in più
                    if (block && block.nodeName === 'P' && !block.textContent.trim() && !block.querySelector('img')) block.remove();
                    region.focus();
                    doc.getSelection().collapse(last, 0);
                    this.range = null;
                    this.sync();
                },
                block: function (event) {
                    this.exec('formatBlock', '<' + event.target.value + '>');
                    event.target.selectedIndex = 0;
                },
                openPanel: function (name) {
                    var selection = this.sheet().ownerDocument.getSelection();
                    var inside = selection.rangeCount && this.sheet().contains(selection.anchorNode);
                    this.range = inside ? selection.getRangeAt(0).cloneRange() : null;
                    var text = inside ? selection.toString().trim() : '';
                    this.needsText = name === 'button' || (name === 'link' && !text);
                    this.panelText = text;
                    this.panelUrl = this.panelAlt = '';
                    this.panelError = false;
                    this.panel = name;
                    var self = this;
                    this.$nextTick(function () { self.$refs[self.needsText ? 'panelText' : 'panelUrl'].focus(); });
                },
                insertPanel: function () {
                    var url = linkAddress(this.panelUrl);
                    if (!url || (this.panel === 'image' && !/^(https?:\/\/|\/)/i.test(url))) {
                        this.panelError = true;
                        return;
                    }
                    var text = escapeHtml(this.panelText.trim() || this.panelUrl.trim());
                    var href = escapeHtml(url);
                    if (this.panel === 'image') {
                        this.exec('insertHTML', '<img src="' + href + '" alt="' + escapeHtml(this.panelAlt) + '" style="display:block;max-width:100%;height:auto;border:0;">');
                    } else if (this.panel === 'button') {
                        // come il bottone delle newsletter: il colore sta sulla cella (Outlook)
                        this.insertBlock('<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 20px;"><tbody><tr>' +
                            '<td align="center" bgcolor="#F5B400" style="background:#F5B400;border-radius:999px;"><a href="' + href +
                            '" style="display:inline-block;padding:16px 30px;font-size:16px;font-weight:bold;line-height:1.2;color:#141414;text-decoration:none;">' +
                            text + '</a></td></tr></tbody></table><p><br></p>');
                    } else if (this.needsText) {
                        this.exec('insertHTML', '<a href="' + href + '">' + text + '</a>');
                    } else {
                        this.exec('createLink', url);
                    }
                    this.panel = '';
                },

                // ── codice e anteprima
                setMode: function (mode) {
                    this.panel = '';
                    if (mode === 'visual') {
                        var region = this.sheet();
                        if (this.layout === 'html' || !region) return;
                        if (region.innerHTML !== this.html) region.innerHTML = this.html;
                    }
                    this.mode = mode;
                    if (mode === 'preview') this.loadPreview();
                },
                codeChanged: function () {
                    if (this.layout === 'brand' && /<(!doctype|html|body)\b/i.test(this.html)) {
                        this.layout = 'html';
                        this.switched = true;
                    }
                },
                // l'anteprima la compone il server: è l'email che partirà
                loadPreview: function () {
                    var form = document.createElement('form');
                    form.method = 'post';
                    form.action = '/admin/email/anteprima';
                    form.target = 'mail-preview';
                    var fields = { _csrf: csrfToken(), html: this.html, layout: this.layout, purpose: this.purpose };
                    Object.keys(fields).forEach(function (name) {
                        var input = document.createElement('textarea');
                        input.name = name;
                        input.value = fields[name];
                        form.appendChild(input);
                    });
                    form.hidden = true;
                    document.body.appendChild(form);
                    form.submit();
                    form.remove();
                },

                // ── clienti
                get matches() {
                    var self = this;
                    return searchCustomers(this.customers, this.q).filter(function (c) {
                        return self.only === 'chosen' ? self.chosen[c.id] : (self.only !== 'subscribed' || c.subscribed);
                    });
                },
                get shown() { return this.matches.slice(0, LIMIT); },
                get chosenIds() {
                    var self = this;
                    return Object.keys(this.chosen).filter(function (id) { return self.chosen[id]; });
                },
                toggleOnly: function (value) { this.only = this.only === value ? '' : value; },
                chooseMatches: function (on) {
                    var self = this;
                    this.matches.forEach(function (c) { self.chosen[c.id] = on; });
                    this.dirty = true;
                }
            };
        });

        window.Alpine.data('mailList', function () {
            return {
                customers: [],
                q: '',
                init: function () { this.customers = readCustomers(this.$el); },
                get matches() { return searchCustomers(this.customers, this.q); },
                get shown() { return this.matches.slice(0, 50); },
                append: function (text) {
                    var ta = this.$refs.members;
                    ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + text;
                    ta.scrollTop = ta.scrollHeight;
                },
                add: function (customers) {
                    var current = this.$refs.members.value.toLowerCase().split(/[\s,;<>]+/);
                    var lines = customers.filter(function (c) { return current.indexOf(c.email.toLowerCase()) === -1; })
                        .map(function (c) { return c.name + ' <' + c.email + '>'; });
                    if (lines.length) this.append(lines.join('\n'));
                },
                readFile: function (event) {
                    var self = this, input = event.target;
                    if (!input.files[0]) return;
                    input.files[0].text().then(function (text) {
                        self.append(text.trim());
                        input.value = '';
                    });
                }
            };
        });

        // Pagina che si aggiorna da sola (avanzamento invio newsletter)
        window.Alpine.data('autoReload', function () {
            return {
                init: function () {
                    var seconds = parseInt(this.$el.getAttribute('data-seconds'), 10) || 15;
                    setTimeout(function () { window.location.reload(); }, seconds * 1000);
                }
            };
        });
    });

    function updateCartBadge(count) {
        // il badge esiste in più punti (nav desktop + pulsante carrello mobile)
        document.querySelectorAll('[data-cart-badge]').forEach(function (badge) {
            badge.textContent = count;
            badge.classList.toggle('hidden', count === 0);
        });
    }

    /** Scrive una quantità nel carrello di sessione (stessa rotta del carrello). */
    function postCartQty(sku, sizeEu, qty) {
        var body = new URLSearchParams();
        body.set('_csrf', csrfToken());
        body.set('sku', sku);
        body.set('size_eu', sizeEu);
        body.set('qty', String(qty));

        return fetch('/carrello/aggiorna', {
            method: 'POST',
            headers: { 'X-Requested-With': 'fetch' },
            body: body,
            credentials: 'same-origin'
        }).then(function (res) {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        });
    }

    // ── Ricerca catalogo: continuità della digitazione tra un invio e l'altro ──
    var SEARCH_DRAFT_KEY = 'scs:catalog-search-draft';

    function rememberSearchDraft() {
        var input = document.querySelector('[data-search-input]');
        if (!input) return;
        try {
            sessionStorage.setItem(SEARCH_DRAFT_KEY, input.value);
        } catch (e) { /* sessionStorage non disponibile: pazienza */ }
    }

    function restoreSearchDraft() {
        var input = document.querySelector('[data-search-input]');
        if (!input) return;
        var draft = null;
        try {
            draft = sessionStorage.getItem(SEARCH_DRAFT_KEY);
            sessionStorage.removeItem(SEARCH_DRAFT_KEY);
        } catch (e) { return; }
        if (draft === null) return;
        // solo se la pagina mostra davvero il risultato di quella ricerca
        if (draft.trim() !== input.value.trim()) return;

        input.value = draft;
        input.focus();
        try {
            input.setSelectionRange(draft.length, draft.length);
        } catch (e) { /* alcuni browser non lo permettono su type=search */ }
    }

    /** Feedback visivo mentre il server ricalcola i filtri del catalogo. */
    function submitWithFeedback(form) {
        if (!form) return;
        // URL condivisibili: fuori i parametri vuoti o ai valori di default
        // (disabilitare un campo lo esclude dall'invio; tanto si naviga via)
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.disabled) return;
            var isChoice = el.type === 'radio' || el.type === 'checkbox';
            var isDefault = el.getAttribute('data-default') !== null && el.value === el.getAttribute('data-default');
            var isEmpty = isChoice ? (el.checked && el.value === '') : String(el.value).trim() === '';
            if (isEmpty || isDefault) el.disabled = true;
        });
        var bar = document.createElement('div');
        bar.className = 'scs-progress fixed inset-x-0 top-0 z-[70] h-0.5 bg-amber-500';
        document.body.appendChild(bar);
        var grid = document.querySelector('[data-catalog-grid]');
        if (grid) {
            grid.classList.add('opacity-40', 'pointer-events-none');
        }
        form.submit();
    }


    // ── Azzera / Ripristina (componenti UX riusabili) ────────────────
    // Un contenitore [data-reset-group] raccoglie i campi su cui agiscono i
    // bottoni [data-reset="clear"] (svuota) e [data-reset="default"] (torna
    // ai valori data-default). Con data-reset-submit il form parte subito
    // (filtri catalogo); altrimenti si notifica il cambio ad Alpine.
    function resetField(el, mode) {
        var def = el.getAttribute('data-default');
        if (el.type === 'checkbox' || el.type === 'radio') {
            var wanted = mode === 'default' && def !== null ? el.value === def : el.value === '';
            if (el.checked === wanted) return false;
            el.checked = wanted;

            return true;
        }
        var next = mode === 'default' && def !== null ? def : '';
        if (el.tagName === 'SELECT' && next === '' && !Array.prototype.some.call(el.options, function (o) { return o.value === ''; })) {
            next = el.options.length ? el.options[0].value : '';
        }
        if (String(el.value) === String(next)) return false;
        el.value = next;

        return true;
    }

    function resetGroup(group, mode) {
        var autosubmit = group.hasAttribute('data-reset-submit');
        var form = null;
        var touched = [];
        group.querySelectorAll('input[name], select[name], textarea[name]').forEach(function (el) {
            if (el.type === 'hidden' || el.disabled) return;
            form = form || el.form;
            if (resetField(el, mode)) touched.push(el);
        });
        if (autosubmit) {
            // un solo invio per tutto il gruppo, non uno per campo
            submitWithFeedback(form);

            return;
        }
        touched.forEach(function (el) {
            el.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        // ── Select/checkbox che inviano il proprio form al change ────
        document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
            el.addEventListener('change', function () {
                submitWithFeedback(el.form);
            });
        });

        // ── Bottoni Azzera / Ripristina ──────────────────────────────
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-reset]');
            if (!btn) return;
            var group = btn.closest('[data-reset-group]');
            if (!group) return;
            e.preventDefault();
            resetGroup(group, btn.getAttribute('data-reset'));
        });

        // ── Campi che inviano il form dopo una pausa di digitazione ──
        // (default 600ms; data-debounce-submit="700" per i campi numerici)
        document.querySelectorAll('[data-debounce-submit]').forEach(function (el) {
            var wait = parseInt(el.getAttribute('data-debounce-submit') || '', 10) || 600;
            var timer = null;
            el.addEventListener('input', function () {
                if (timer) clearTimeout(timer);
                // uno spazio in coda vuol dire "sto per scrivere un'altra
                // parola": si aspetta di più prima di interrompere con un invio
                var pending = typeof el.value === 'string' && /\s$/.test(el.value);
                timer = setTimeout(function () {
                    rememberSearchDraft();
                    submitWithFeedback(el.form);
                }, pending ? wait * 2 : wait);
            });
        });

        // Ricerca catalogo: dopo l'invio la pagina si ricarica, quindi si
        // rimette il fuoco nel campo col testo esatto digitato (spazio finale
        // incluso: il server lo taglia e "air " + "max" diventerebbe "airmax").
        restoreSearchDraft();

        // ── Copia SKU negli appunti ──────────────────────────────────
        document.querySelectorAll('[data-copy]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var text = btn.getAttribute('data-copy') || '';
                var done = function () {
                    btn.classList.add('text-emerald-500');
                    var message = btn.getAttribute('data-copy-toast');
                    if (message) toast(message);
                    setTimeout(function () { btn.classList.remove('text-emerald-500'); }, 1200);
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(done);
                } else {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                    done();
                }
            });
        });

        // ── Conferma prima del submit (es. eliminazione regole margine) ──
        document.querySelectorAll('form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (!window.confirm(form.getAttribute('data-confirm') || '')) e.preventDefault();
            });
        });

        // ── Fallback immagini prodotto ───────────────────────────────
        // in capture: 'error' non fa bubbling, e così copre anche le immagini
        // create dopo il caricamento (scheda rapida, "carica altri")
        document.addEventListener('error', function (e) {
            var img = e.target;
            if (!img || img.tagName !== 'IMG') return;
            var fallback = img.getAttribute('data-fallback');
            if (fallback && img.getAttribute('src') !== fallback) {
                img.src = fallback;
            }
        }, true);

        // ── Pagine pubbliche: comparsa dei blocchi allo scroll ───────
        // Lo stato nascosto lo aggiunge il JS: senza JS resta tutto visibile.
        var revealEls = document.querySelectorAll('[data-reveal]');
        if (revealEls.length && 'IntersectionObserver' in window) {
            revealEls.forEach(function (el) { el.classList.add('scs-reveal-init'); });
            var revealObserver = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) return;
                    entry.target.classList.remove('scs-reveal-init');
                    entry.target.classList.add('scs-reveal-in');
                    revealObserver.unobserve(entry.target);
                });
            }, { rootMargin: '0px 0px -8% 0px', threshold: 0.06 });
            revealEls.forEach(function (el) { revealObserver.observe(el); });
        }

        // ── Numeri che "contano" fino al valore quando entrano in vista ──
        // data-countup="14": il testo nel markup è già il valore finale
        // (senza JS o con movimento ridotto resta quello).
        var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var counters = document.querySelectorAll('[data-countup]');
        if (counters.length && !reduceMotion && 'IntersectionObserver' in window) {
            var countObserver = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) return;
                    countObserver.unobserve(entry.target);
                    var el = entry.target;
                    var target = parseInt(el.getAttribute('data-countup'), 10) || 0;
                    var suffix = el.getAttribute('data-suffix') || '';
                    var start = null;
                    var duration = 1400;
                    function frame(ts) {
                        if (start === null) start = ts;
                        var p = Math.min(1, (ts - start) / duration);
                        var eased = 1 - Math.pow(1 - p, 3);
                        el.textContent = Math.round(target * eased) + suffix;
                        if (p < 1) window.requestAnimationFrame(frame);
                    }
                    el.textContent = '0' + suffix;
                    window.requestAnimationFrame(frame);
                });
            }, { threshold: 0.4 });
            counters.forEach(function (el) { countObserver.observe(el); });
        }

        // ── Alone che segue il mouse sulle card [data-spotlight] ─────
        // Le coordinate vanno in variabili CSS via CSSOM (ammesso dalla CSP).
        document.querySelectorAll('[data-spotlight]').forEach(function (card) {
            card.addEventListener('pointermove', function (e) {
                var rect = card.getBoundingClientRect();
                card.style.setProperty('--x', (e.clientX - rect.left) + 'px');
                card.style.setProperty('--y', (e.clientY - rect.top) + 'px');
            });
        });

        // ══ Catalogo ════════════════════════════════════════════════
        // ── Scheda rapida: ordina taglia per taglia senza cambiare pagina ──
        // Senza JS il bottone della card resta un POST /carrello/aggiungi
        // (prodotto nel carrello, taglie da scegliere lì).
        function openQuickview(raw) {
            var product;
            try { product = JSON.parse(raw); } catch (e) { return false; }
            product.sizes = (product.sizes || []).map(function (s) {
                return { size_eu: s.size_eu, size_us: s.size_us, quantity: s.quantity, price: s.price, qty: 0 };
            });
            window.dispatchEvent(new CustomEvent('scs-quickview', { detail: product }));
            // il pannello prende il fuoco: Esc e Tab restano dentro la scheda
            setTimeout(function () {
                var panel = document.querySelector('[data-qv-panel]');
                if (panel) panel.focus();
            }, 60);

            return true;
        }

        document.addEventListener('click', function (e) {
            var trigger = e.target.closest('[data-quickview]');
            if (!trigger) return;
            if (openQuickview(trigger.getAttribute('data-product') || '')) e.preventDefault();
        });

        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-warehouse-add]');
            if (!btn) return;
            var sku = btn.getAttribute('data-warehouse-add');
            window.dispatchEvent(new CustomEvent('scs-quickview-close'));
            window.dispatchEvent(new CustomEvent('warehouse-add', { detail: { sku: sku, opener: btn } }));
        });

        // magazzino: la card apre carico/scarico; ctrl/cmd aprono la modifica in una scheda nuova
        document.addEventListener('click', function (e) {
            var link = e.target.closest('[data-warehouse-open]');
            if (!link || !window.Alpine || e.ctrlKey || e.metaKey || e.shiftKey) return;
            e.preventDefault();
            window.dispatchEvent(new CustomEvent('warehouse-open', { detail: link.closest('[data-warehouse-card]') }));
        });

        document.addEventListener('submit', function (e) {
            var form = e.target.closest('form[data-quickview-form]');
            if (!form) return;
            if (openQuickview(form.getAttribute('data-product') || '')) e.preventDefault();
        });

        // aggiunta al carrello dalla scheda rapida: una riga per taglia
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-qv-submit]');
            if (!btn) return;
            var panel = document.querySelector('[data-qv-panel]');
            var sku = panel ? panel.getAttribute('data-qv-sku') : '';
            if (!sku) return;

            var rows = [];
            panel.querySelectorAll('[data-qv-qty]').forEach(function (input) {
                var qty = parseInt(input.value || '0', 10) || 0;
                if (qty > 0) rows.push({ size: input.getAttribute('data-size') || '', qty: qty });
            });
            if (rows.length === 0) return;

            btn.disabled = true;
            var pieces = 0;
            var chain = Promise.resolve();
            var lastTotal = null;
            rows.forEach(function (row) {
                chain = chain.then(function () {
                    return postCartQty(sku, row.size, row.qty).then(function (data) {
                        pieces += data.applied;
                        lastTotal = data.total_items;
                    });
                });
            });
            chain.then(function () {
                if (lastTotal !== null) updateCartBadge(lastTotal);
                toast((btn.getAttribute('data-added-label') || '+:n').replace(':n', String(pieces)));
                window.dispatchEvent(new CustomEvent('scs-quickview-close'));
            }).catch(function () {
                toast(btn.getAttribute('data-error-label') || 'Error', 'error');
            }).then(function () {
                btn.disabled = false;
            });
        });

        // ── "Carica altri": accoda le card della pagina successiva ───
        var loadMoreBtn = document.querySelector('[data-loadmore]');
        var loadMoreWrap = document.querySelector('[data-loadmore-wrap]');
        if (loadMoreBtn && loadMoreWrap) {
            var pagination = document.querySelector('[data-pagination]');
            if (pagination) pagination.classList.add('hidden');
            loadMoreWrap.classList.remove('hidden');
            loadMoreWrap.classList.add('flex');

            var autoLoad = false;
            var loading = false;
            var loadNext = function () {
                if (loading) return;
                var url = loadMoreBtn.getAttribute('data-next-url');
                var next = parseInt(loadMoreBtn.getAttribute('data-next-page') || '2', 10);
                var totalPages = parseInt(loadMoreBtn.getAttribute('data-total-pages') || '1', 10);
                var grid = document.querySelector('[data-catalog-grid]');
                if (!url || !grid) return;

                loading = true;
                loadMoreBtn.disabled = true;
                loadMoreBtn.textContent = loadMoreBtn.getAttribute('data-loading-label') || '…';

                fetch(url, { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
                    .then(function (res) {
                        if (!res.ok) throw new Error('HTTP ' + res.status);
                        return res.text();
                    })
                    .then(function (html) {
                        var holder = document.createElement('div');
                        holder.innerHTML = html;
                        while (holder.firstElementChild) grid.appendChild(holder.firstElementChild);

                        if (next + 1 > totalPages) {
                            loadMoreWrap.remove();
                            return;
                        }
                        loadMoreBtn.setAttribute('data-next-page', String(next + 1));
                        loadMoreBtn.setAttribute('data-next-url', url.replace('page=' + next, 'page=' + (next + 1)));
                        loadMoreBtn.textContent = loadMoreBtn.getAttribute('data-label') || '+';
                        loadMoreBtn.disabled = false;
                    })
                    .catch(function () {
                        // fallback onesto: si torna alla paginazione classica
                        loadMoreWrap.classList.add('hidden');
                        if (pagination) pagination.classList.remove('hidden');
                    })
                    .then(function () { loading = false; });
            };

            loadMoreBtn.addEventListener('click', function () {
                autoLoad = true; // dopo la prima volta prosegue da solo scorrendo
                loadNext();
            });

            if ('IntersectionObserver' in window) {
                new IntersectionObserver(function (entries) {
                    if (autoLoad && entries[0] && entries[0].isIntersecting) loadNext();
                }, { rootMargin: '400px' }).observe(loadMoreWrap);
            }
        }

        // ── "/" mette a fuoco la ricerca, Esc la svuota ──────────────
        var searchInput = document.querySelector('[data-search-input]');
        if (searchInput) {
            document.addEventListener('keydown', function (e) {
                var tag = (e.target.tagName || '').toLowerCase();
                if (e.key === '/' && tag !== 'input' && tag !== 'textarea' && tag !== 'select') {
                    e.preventDefault();
                    searchInput.focus();
                    searchInput.select();
                }
            });
        }

        // ── Torna su ─────────────────────────────────────────────────
        var backToTop = document.querySelector('[data-back-to-top]');
        if (backToTop) {
            var toggleBackToTop = function () {
                var show = window.scrollY > 700;
                backToTop.classList.toggle('hidden', !show);
                backToTop.classList.toggle('flex', show);
            };
            window.addEventListener('scroll', toggleBackToTop, { passive: true });
            backToTop.addEventListener('click', function () {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
            toggleBackToTop();
        }

        // ── Righe cliccabili: tutta la riga apre il dettaglio del record ──
        // Progressive enhancement: ogni riga contiene comunque il link vero
        // (prima cella) per tastiera e navigazione senza JS. Click su link,
        // bottoni o campi interni restano loro; ctrl/cmd/tasto centrale
        // aprono in una nuova scheda come su un link normale.
        document.querySelectorAll('[data-row-link]').forEach(function (row) {
            var href = row.getAttribute('data-row-link');
            if (!href) return;
            var newTab = row.getAttribute('data-row-link-target') === '_blank';
            var isInteractive = function (target) {
                return target.closest && target.closest('a, button, input, select, textarea, label, form');
            };
            var hasSelection = function () {
                var sel = window.getSelection();
                return sel && sel.type === 'Range' && sel.toString().trim() !== '';
            };
            row.classList.add('cursor-pointer');
            row.addEventListener('click', function (e) {
                if (isInteractive(e.target) || hasSelection()) return;
                if (newTab || e.ctrlKey || e.metaKey) window.open(href, '_blank', 'noopener');
                else window.location.assign(href);
            });
            row.addEventListener('auxclick', function (e) {
                if (e.button !== 1 || isInteractive(e.target)) return;
                e.preventDefault();
                window.open(href, '_blank', 'noopener');
            });
        });

        // ── Form ordine: anteprima VAT per paese (il server resta la verità) ──
        var vatPreview = document.querySelector('[data-vat-preview]');
        if (vatPreview) {
            var vatCountries = [];
            try { vatCountries = JSON.parse(vatPreview.getAttribute('data-countries') || '[]'); } catch (e) { vatCountries = []; }
            var vatByCode = {};
            vatCountries.forEach(function (c) { vatByCode[c.code] = c; });
            // la spedizione è accessoria ai beni: entra nell'imponibile VAT
            var netCents = Math.round(parseFloat(vatPreview.getAttribute('data-net') || '0') * 100)
                + Math.round(parseFloat(vatPreview.getAttribute('data-shipping') || '0') * 100);
            var countrySelect = document.getElementById('o-country');
            var vatCharged = vatPreview.getAttribute('data-vat-charged') !== '0';
            var vatNumberInput = document.getElementById('o-vat-number');

            var updateVatPreview = function () {
                var code = countrySelect ? countrySelect.value : 'IT';
                // VAT_ON_ORDER=0: nessuna imposta addebitata, si bonifica il netto
                if (!vatCharged) {
                    var noneLabel = vatPreview.querySelector('[data-vat-label]');
                    if (noneLabel) noneLabel.textContent = vatPreview.getAttribute('data-label-none') || '';
                    var noneAmount = vatPreview.querySelector('[data-vat-amount]');
                    if (noneAmount) noneAmount.textContent = '—';
                    var noneGross = vatPreview.querySelector('[data-vat-gross]');
                    if (noneGross) noneGross.textContent = formatEur(netCents / 100);
                    var noneHint = vatPreview.querySelector('[data-vat-hint]');
                    if (noneHint) noneHint.textContent = vatPreview.getAttribute('data-hint-none') || '';

                    return;
                }
                var entry = vatByCode[code] || { rate: 0, is_eu: true };
                var hasVatNumber = vatNumberInput && vatNumberInput.value.trim() !== '';
                var scheme, rate;
                if (!entry.is_eu) { scheme = 'export'; rate = 0; }
                else if (code !== 'IT' && hasVatNumber) { scheme = 'reverse'; rate = 0; }
                else { scheme = code === 'IT' ? 'domestic' : 'eu'; rate = entry.rate; }
                var vatCents = Math.round(netCents * rate / 100);

                var label = (vatPreview.getAttribute('data-label-' + scheme) || '').replace(':rate', String(rate));
                var labelEl = vatPreview.querySelector('[data-vat-label]');
                if (labelEl) labelEl.textContent = label;
                var amountEl = vatPreview.querySelector('[data-vat-amount]');
                if (amountEl) amountEl.textContent = formatEur(vatCents / 100);
                var grossEl = vatPreview.querySelector('[data-vat-gross]');
                if (grossEl) grossEl.textContent = formatEur((netCents + vatCents) / 100);
                var hintEl = vatPreview.querySelector('[data-vat-hint]');
                if (hintEl) hintEl.textContent = vatPreview.getAttribute('data-hint-' + scheme) || '';
            };
            if (countrySelect) countrySelect.addEventListener('change', updateVatPreview);
            if (vatNumberInput) vatNumberInput.addEventListener('input', updateVatPreview);
            updateVatPreview();
        }

        // ── Richiesta ordine: countdown di ripensamento PRIMA dell'invio ──
        // Nulla parte (né email né ordine al fornitore) finché il countdown
        // non scade; "Annulla" riporta al form. Senza JS: invio diretto.
        var orderForm = document.querySelector('[data-order-form]');
        if (orderForm) {
            var countdownBox = orderForm.querySelector('[data-submit-countdown]');
            var countdownText = orderForm.querySelector('[data-countdown-text]');
            var cancelBtn = orderForm.querySelector('[data-countdown-cancel]');
            var submitBtn = orderForm.querySelector('[data-order-submit]');
            var countdownTimer = null;

            var stopCountdown = function () {
                if (countdownTimer) { clearInterval(countdownTimer); countdownTimer = null; }
                if (countdownBox) countdownBox.classList.add('hidden');
                if (submitBtn) { submitBtn.classList.remove('hidden'); submitBtn.disabled = false; }
            };

            orderForm.addEventListener('submit', function (e) {
                if (orderForm.dataset.countdownDone === '1' || !countdownBox) return;
                if (!orderForm.checkValidity()) return; // lascia i messaggi nativi del browser
                e.preventDefault();
                var remaining = parseInt(orderForm.getAttribute('data-countdown-seconds') || '15', 10);
                var template = countdownBox.getAttribute('data-text-template') || ':s';
                var render = function () {
                    if (countdownText) countdownText.textContent = template.replace(':s', String(remaining));
                };
                if (submitBtn) { submitBtn.disabled = true; submitBtn.classList.add('hidden'); }
                countdownBox.classList.remove('hidden');
                countdownBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                render();
                countdownTimer = setInterval(function () {
                    remaining--;
                    if (remaining <= 0) {
                        clearInterval(countdownTimer);
                        countdownTimer = null;
                        orderForm.dataset.countdownDone = '1';
                        orderForm.submit();
                        return;
                    }
                    render();
                }, 1000);
            });

            if (cancelBtn) cancelBtn.addEventListener('click', stopCountdown);
        }

        // ── Carrello: quantità via fetch, viste mobile e desktop in sincrono ──
        // Ogni taglia esiste due volte nel DOM (tessere mobile + tabella
        // desktop): si aggiornano entrambe, come tutti i riepiloghi presenti.
        var cartInputs = document.querySelectorAll('[data-cart-qty]');
        if (cartInputs.length) {
            var setAllText = function (selector, text) {
                document.querySelectorAll(selector).forEach(function (el) { el.textContent = text; });
            };
            var toggleAll = function (selector, className, on) {
                document.querySelectorAll(selector).forEach(function (el) { el.classList.toggle(className, on); });
            };

            var renderCart = function (data, source) {
                // stesse quantità nelle due viste della stessa taglia
                document.querySelectorAll('[data-cart-qty][data-sku="' + (source.getAttribute('data-sku') || '') +
                    '"][data-size="' + (source.getAttribute('data-size') || '') + '"]').forEach(function (twin) {
                    twin.value = data.applied;
                });

                var section = source.closest('[data-cart-product]');
                if (section) {
                    section.querySelectorAll('[data-product-total]').forEach(function (el) {
                        el.textContent = formatEur(data.product_total);
                    });
                    section.querySelectorAll('[data-product-items]').forEach(function (el) {
                        el.textContent = data.product_items;
                    });
                }

                setAllText('[data-summary-items]', data.total_items);
                setAllText('[data-summary-total]', formatEur(data.total_amount));
                setAllText('[data-summary-discount]', formatEur(data.discount_amount));

                // spedizione: gratuita da N pezzi in su (il server resta la verità)
                var summary = document.querySelector('[data-shipping-free-from]');
                var shippingCents = Math.round(parseFloat(data.shipping_amount || '0') * 100);
                if (summary) {
                    setAllText('[data-summary-shipping]', data.shipping_free
                        ? (summary.getAttribute('data-shipping-free-label') || '')
                        : formatEur(shippingCents / 100));
                    toggleAll('[data-summary-shipping]', 'text-emerald-600', !!data.shipping_free);

                    setAllText('[data-shipping-hint]', data.shipping_items_to_free === 1
                        ? (summary.getAttribute('data-shipping-to-free-one') || '')
                        : (summary.getAttribute('data-shipping-to-free-template') || '')
                            .replace(':n', String(data.shipping_items_to_free)));
                    toggleAll('[data-shipping-hint]', 'hidden', !!data.shipping_free || data.total_items === 0);
                }

                // stima VAT/totale lordo dal rate del paese selezionato
                // (imponibile = merce − sconto + spedizione)
                var rateEl = document.querySelector('[data-vat-rate]');
                if (rateEl) {
                    var rate = parseFloat(rateEl.getAttribute('data-vat-rate')) || 0;
                    var netCents = Math.round(parseFloat(data.total_amount) * 100)
                        - Math.round(parseFloat(data.discount_amount || '0') * 100) + shippingCents;
                    var vatCents = Math.round(netCents * rate / 100);
                    // imposta non addebitata: la riga resta "—", il totale è il netto
                    if (rateEl.getAttribute('data-vat-charged') === '0') {
                        setAllText('[data-summary-vat]', '—');
                    } else {
                        setAllText('[data-summary-vat]', formatEur(vatCents / 100));
                    }
                    setAllText('[data-summary-gross]', formatEur((netCents + vatCents) / 100));
                }

                updateCartBadge(data.total_items);
                toggleAll('[data-minimum-warning]', 'hidden', data.meets_minimum);
                document.querySelectorAll('[data-proceed]').forEach(function (proceed) {
                    proceed.classList.toggle('pointer-events-none', !data.meets_minimum);
                    proceed.classList.toggle('bg-neutral-200', !data.meets_minimum);
                    proceed.classList.toggle('text-neutral-400', !data.meets_minimum);
                    proceed.classList.toggle('bg-neutral-900', data.meets_minimum);
                    proceed.classList.toggle('text-white', data.meets_minimum);
                });
            };

            var pushQty = function (input) {
                var max = parseInt(input.max || '0', 10);
                var qty = Math.max(0, Math.min(parseInt(input.value || '0', 10) || 0, max));
                input.value = qty;

                postCartQty(input.getAttribute('data-sku') || '', input.getAttribute('data-size') || '', qty)
                    .then(function (data) { renderCart(data, input); })
                    .catch(function () {
                        // in caso di errore ricarica: lo stato server resta la verità
                        window.location.reload();
                    });
            };

            cartInputs.forEach(function (input) {
                input.addEventListener('change', function () { pushQty(input); });
            });

            // stepper +/- delle tessere taglia (mobile)
            document.addEventListener('click', function (e) {
                var step = e.target.closest('[data-qty-step]');
                if (!step) return;
                var input = step.parentElement.querySelector('[data-cart-qty]');
                if (!input || input.disabled) return;
                var max = parseInt(input.max || '0', 10);
                var next = (parseInt(input.value || '0', 10) || 0) + parseInt(step.getAttribute('data-qty-step'), 10);
                input.value = Math.max(0, Math.min(next, max));
                pushQty(input);
            });
        }
    });
})();
