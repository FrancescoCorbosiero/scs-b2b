<?php

declare(strict_types=1);

/**
 * Testi legali in inglese: traduzione di lang/legal/it.php, stessa struttura
 * (stesse sezioni, stesso numero di voci, stessi segnaposto).
 */
return [
    'privacy' => [
        'title' => 'Privacy notice',
        'intro' => 'This notice explains which personal data we process on :site, why, for how long, and what rights you have (Articles 13 and 14 of Regulation (EU) 2016/679, the “GDPR”).',
        'sections' => [
            [
                'title' => 'Data controller',
                'text' => [
                    ':company, :owner, business address: :registered_office, VAT number :vat.',
                    'For any request about your data, write to :email.',
                ],
            ],
            [
                'title' => 'What data we process',
                'list' => [
                    'Profile request and account: company, VAT number, contact person\'s name, email, phone, address, country, language and any notes you write. Your password is stored only in irreversible hashed form.',
                    'Order requests: contact and billing details, delivery address, products, amounts and notes.',
                    'Delivery recipient: if you have goods shipped to a customer of yours, their name, address and phone number, which you give us.',
                    'Newsletter: your choice, when and how you made it and the list of emails sent.',
                    'Technical data: IP address and browser type saved with profile and order requests, login attempts, and technical server logs.',
                ],
                'text' => [
                    'We do not ask for payment card details: payment is by bank transfer only. We do not carry out profiling or make automated decisions about you.',
                ],
            ],
            [
                'title' => 'Why we use it and on what basis',
                'list' => [
                    'Assessing your profile request and managing your account, orders, payments, deliveries and support: performance of a contract or pre-contractual steps (Art. 6.1.b GDPR) and, for contact persons\' and recipients\' data, our legitimate interest in carrying out the supply (Art. 6.1.f).',
                    'Invoicing, accounting and tax duties: legal obligation (Art. 6.1.c).',
                    'Website security, preventing abuse and protecting our rights: legitimate interest (Art. 6.1.f).',
                    'Newsletter with news and offers: consent (Art. 6.1.a), which is optional. You can withdraw it at any time from your account or from the link in every email, with no effect on your account or orders.',
                ],
                'text' => [
                    'The required fields in our forms are needed to activate your profile or fulfil your order: without them we cannot proceed.',
                ],
            ],
            [
                'title' => 'Who we share it with',
                'text' => ['We do not sell your data. We share it only with those needed to provide the service:'],
                'list' => [
                    'the supplier that prepares and ships the goods, and couriers: name, address, phone and contact email for delivery;',
                    'the provider of the server hosting the site: :hosting;',
                    'the email delivery provider: :email_provider;',
                    'those who develop and maintain the site, only when needed for technical support;',
                    'our bank, accountant and advisers, for payments and compliance;',
                    'public authorities, where required by law.',
                ],
            ],
            [
                'title' => 'Content loaded from other sites',
                'text' => [
                    'Some product images are hosted on the servers of our supplier or our main website, and the “Made by Alpacode” mark in the footer comes from alpacode.it. To show them, your browser connects to those servers, which receive your IP address and technical connection data.',
                    'Links to WhatsApp and to our main website lead to services with their own privacy notices.',
                ],
            ],
            [
                'title' => 'Transfers outside the European Economic Area',
                'text' => [
                    'If we ship to the United Kingdom or Switzerland, delivery details reach couriers in those countries, which the European Commission recognises as adequate. Amazon Web Services may also process data in the United States, on the basis of a European Commission adequacy decision (Data Privacy Framework) or standard contractual clauses. If another recipient processes data outside the European Economic Area, the transfer takes place only with one of the safeguards set out in Articles 44-49 GDPR. You can ask us which ones by writing to :email.',
                ],
            ],
            [
                'title' => 'How long we keep it',
                'list' => [
                    'Orders, payments and accounting documents: 10 years, as required by law (Article 2220 of the Italian Civil Code).',
                    'Account: until it is deleted, which you can request at any time.',
                    'Profile requests not approved: 12 months.',
                    'Newsletter: until you withdraw consent; proof of your choice for the following 24 months.',
                    'Login attempts: about 7 days.',
                    'Technical server logs: 6 months. Backups: as long as they are needed to restore the service, then they are replaced by newer ones.',
                ],
            ],
            [
                'title' => 'Your rights',
                'text' => [
                    'You can ask for access to your data, rectification, erasure, restriction and portability, and object to processing based on legitimate interest (Articles 15-22 GDPR). You can always object to the use of your data for marketing. Write to :email: we reply within one month.',
                    'You can also lodge a complaint with the Italian data protection authority (www.garanteprivacy.it) or the authority of the country where you live or work.',
                ],
            ],
            [
                'title' => 'If you are the recipient of a delivery',
                'text' => [
                    'We received your name, address and phone number from the reseller you bought from, and we use them only to deliver the goods and meet related legal duties. You have the same rights described above.',
                ],
            ],
        ],
    ],

    'cookie' => [
        'title' => 'Cookies and browser storage',
        'intro' => 'Our site uses only technical tools, needed to make it work or to remember a choice of yours. We do not use analytics, advertising or profiling cookies: that is why you do not see a banner asking for consent.',
        'sections' => [
            [
                'title' => 'What we store',
                'list' => [
                    'b2b_session (cookie): keeps your session open, remembers login, cart, language, country and preferences, and protects forms. It is deleted when you close the browser; if you choose “Remember me” it lasts :session_days days.',
                    'scs-catalog-howto (browser local storage): remembers whether you opened or closed the catalogue instructions box. It stays until you delete it.',
                    'scs:catalog-search-draft (tab storage): briefly keeps the text you are searching for while the page refreshes. It is deleted right after, or when you close the tab.',
                ],
            ],
            [
                'title' => 'Content from other sites',
                'text' => [
                    'Some product images and the “Made by Alpacode” mark come from other servers (see the privacy notice). We use them only to show that content, not to track you. The Alpacode mark stores nothing in your browser. Cookies from the image servers: [[to be checked before publication]].',
                ],
            ],
            [
                'title' => 'How to delete them',
                'text' => [
                    'You can delete or block cookies and storage in your browser settings. Without b2b_session you cannot log in or send forms.',
                    'If we add non-technical tools in the future, we will ask for your consent first.',
                ],
            ],
        ],
    ],

    'terms' => [
        'title' => 'General terms of sale',
        'intro' => 'These terms govern the use of :site and orders between :company (“we”) and resellers who buy with a VAT number (the “customer”).',
        'sections' => [
            [
                'title' => 'Who sells',
                'text' => [':company, :owner, business address: :registered_office, VAT number :vat, REA (business register) number: :rea. Contact: :email.'],
            ],
            [
                'title' => 'Who the service is for',
                'text' => [
                    'We sell only to those buying in the course of their business, with a VAT number. We do not sell to consumers: the right of withdrawal under the Italian Consumer Code does not apply.',
                    'Profiles are activated after we check the details. The customer guarantees that the details are correct and up to date and keeps their credentials safe.',
                ],
            ],
            [
                'title' => 'Products and prices',
                'text' => [
                    'The catalogue shows models, sizes and availability, which change frequently. Images are indicative.',
                    'Prices are in euros, excluding VAT. Before sending, the summary shows goods, shipping and VAT treatment based on the country and VAT number provided.',
                    'Trademarks and product names belong to their respective owners.',
                ],
            ],
            [
                'title' => 'Orders and conclusion of the contract',
                'list' => [
                    'The minimum order is :min_items items, which can be mixed.',
                    'The customer fills the cart, enters their details, checks the summary and sends the order request. Before sending they can correct or cancel everything; afterwards they can write to us.',
                    'The request is an offer to buy. The customer immediately receives an email with a summary and payment instructions.',
                    'The contract is concluded when, once payment is received, we send the order confirmation email.',
                    'We keep the request in electronic form; customers with a personal account can find it there. The contract is available in Italian and English.',
                ],
            ],
            [
                'title' => 'Payment and documents',
                'text' => [
                    'Payment is by bank transfer only, using the details and reference given in the email. Payment must be made within 7 days of the request; after that we may cancel it, because prices and availability change frequently.',
                    'With the confirmation we send a pro-forma receipt, which is not a tax document. The invoice follows the applicable rules.',
                ],
            ],
            [
                'title' => 'Availability',
                'text' => [
                    'We check availability when the request is sent. If an item sells out before confirmation we tell the customer and agree how to change the order; if no agreement is reached, we refund what has already been paid for the missing items.',
                ],
            ],
            [
                'title' => 'Shipping and delivery',
                'text' => [
                    'We ship to the 27 European Union countries, the United Kingdom and Switzerland. Delivery normally takes :days_min-:days_max working days from order confirmation; this is an indicative time.',
                    'Shipping is free from :free_from pairs, otherwise it costs :fee (excluding VAT). For deliveries outside the European Union, duties, import taxes and customs charges are paid by the customer.',
                ],
            ],
            [
                'title' => 'Direct delivery to a reseller\'s customer',
                'text' => [
                    'The customer can ask us to ship to a buyer of theirs. The contract remains between us and the customer, who is the only seller towards their buyer.',
                    'The customer gives us only the data needed for delivery, guarantees they are entitled to do so and informs the recipient.',
                ],
            ],
            [
                'title' => 'Defects and returns',
                'text' => [
                    'The statutory warranties for sales between businesses apply (Articles 1490 and following of the Italian Civil Code), including the duty to report defects within 8 days of discovery (Article 1495). Reports must be sent to :email with the order number and photos.',
                    'Returns for reasons other than defects or shipping errors are accepted only if agreed in writing beforehand; goods must be returned new, in their original packaging and at the customer\'s expense. If the error or defect is ours, we pay for collection.',
                ],
            ],
            [
                'title' => 'Personal data',
                'text' => ['We process personal data as described in the privacy notice published on this site.'],
            ],
            [
                'title' => 'Governing law and disputes',
                'text' => [
                    'Italian law applies. Disputes are heard by the court that has jurisdiction under the law.',
                    'Each order is governed by the version of the terms in force when the request is sent.',
                ],
            ],
        ],
    ],
];
