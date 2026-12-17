<?php

return [
    'label' => 'WHMCS',
    'description' => 'Klanten, producten, orders, facturen met betalingen, tegoed, services, domeinen, tickets en promoties uit een WHMCS-database, alleen-lezen. Nog niet getest tegen een echte WHMCS-installatie: controleer de dry-run zorgvuldig.',

    'fields' => [
        'host' => 'Databasehost',
        'host_help' => 'De MySQL- of MariaDB-server van je WHMCS-installatie. Gebruik 127.0.0.1 met een SSH-tunnel als de database niet bereikbaar is vanaf deze server.',
        'port' => 'Poort',
        'database' => 'Databasenaam',
        'username' => 'Databasegebruiker',
        'username_help' => 'Maak een gebruiker die alleen mag lezen (GRANT SELECT). De importer schrijft nooit en waarschuwt als de gebruiker dat wel kan.',
        'password' => 'Databasewachtwoord',
    ],

    'check' => [
        'ok' => 'Alleen-lezen verbonden met een WHMCS-database.',
        'version' => 'WHMCS :version',
        'not_whmcs' => 'Deze database lijkt geen ondersteunde WHMCS-database (8.0 of later). Ontbreekt: :tables.',
        'too_old' => 'Dit is WHMCS :version. De importer heeft WHMCS 8.0 of later nodig.',
        'write_privileges' => 'Deze databasegebruiker mag ook gegevens wijzigen (:privileges). De importer leest alleen, maar een gebruiker met alleen SELECT is veiliger.',
        'newer' => 'Deze WHMCS (:version) is nieuwer dan de versies waarvoor de importer gebouwd is (8.0 tot 9.0). Controleer de dry-run zorgvuldig.',
        'untested' => 'Deze importer is gebouwd op de gepubliceerde database- en API-documentatie van WHMCS en getest op voorbeelddata, nog niet op een echte WHMCS-installatie. Controleer de dry-run en het rapport voor je importeert, en laat WHMCS draaien tot je het resultaat gecontroleerd hebt.',
    ],

    'errors' => [
        'connect' => 'Kon niet verbinden met de database. Controleer host, poort, databasenaam, gebruiker en wachtwoord, en of deze server de database mag bereiken.',
        'details' => 'Vul een geldige host, poort en databasenaam in.',
        'driver' => 'Deze server kan niet verbinden met MySQL of MariaDB: de PHP-extensie pdo_mysql ontbreekt.',
        'read_only' => 'De database aanvaardde geen alleen-lezen-sessie, dus er is niets gelezen.',
        'query' => 'Lezen uit de WHMCS-database is mislukt. De database is misschien veranderd of de gebruiker mag niet elke tabel lezen.',
        'closed' => 'De verbinding met de WHMCS-database is al gesloten.',
    ],

    'warnings' => [
        'product_without_price' => 'Het product heeft geen ingeschakelde prijs in de standaardvaluta van WHMCS en is niet geïmporteerd.',
        'cycle_not_offered' => 'Services gebruiken een factuurperiode die het product niet meer aanbiedt; die periode is als product met prijs 0 geïmporteerd. Stel een prijs in voor je het verkoopt.',
        'option_quantity_price' => 'Een aantal-optie heeft in de bron een prijs per stuk; in deze winkel is ze zonder prijs geïmporteerd.',
        'owner_email_differs' => 'De login van dit account heeft een ander e-mailadres dan het account, dus het wachtwoord is niet overgenomen.',
        'additional_users' => 'In de bron konden meer gebruikers op dit account inloggen; alleen het account zelf is geïmporteerd.',
        'closed_account' => 'Het account is in de bron gesloten; het is als klant zonder wachtwoord geïmporteerd.',
        'coupon_type' => 'De promotie is een prijsoverschrijving of gratis setup, wat deze winkel niet kent; ze is niet geïmporteerd.',
        'coupon_fraction' => 'De promotie is een percentage met decimalen, wat deze winkel niet ondersteunt; ze is niet geïmporteerd.',
        'order_without_items' => 'De order heeft in de bron geen services of domeinen en is niet geïmporteerd.',
        'order_total_differs' => 'Het ordertotaal in de bron verschilt van de som van de items (bijvoorbeeld door een promotie of productaddon); de order toont de items.',
        'addons_not_imported' => 'Productaddons worden niet geïmporteerd; ze staan alleen in het rapport.',
        'collections' => 'De factuur staat in de bron in incasso; ze is als openstaand geïmporteerd.',
        'second_tax_level' => 'De factuur heeft twee belastingniveaus; het belastingbedrag is exact, het getoonde tarief is de som van beide tarieven.',
        'credit_ledger_differs' => 'Het tegoed verschilt van de som van de tegoedgeschiedenis in de bron; het tegoed dat WHMCS toont is geïmporteerd.',
        'refund_unmatched' => 'Een terugbetaling in de bron verwijst niet naar een betaling van deze factuur en is niet geïmporteerd.',
        'ticket_without_client' => 'Het ticket is geopend door een bezoeker zonder account en is niet geïmporteerd.',
    ],

    'cycles' => [
        'monthly' => 'Maandelijks',
        'quarterly' => 'Per kwartaal',
        'semiannually' => 'Halfjaarlijks',
        'annually' => 'Jaarlijks',
        'biennially' => 'Tweejaarlijks',
        'triennially' => 'Driejaarlijks',
        'onetime' => 'Eenmalig',
        'free' => 'Gratis',
    ],

    'tax' => 'Btw',

    'limitations' => [
        'Nog niet getest tegen een echte WHMCS-installatie: de importer volgt de gepubliceerde database- en API-documentatie van WHMCS (WHMCS 8.0 tot 9.0) en is getest op voorbeelddata.',
        'Wachtwoorden blijven alleen behouden als de login van de accounteigenaar het e-mailadres van het account heeft en WHMCS een bcrypt-hash bewaarde; andere klanten kiezen een nieuw wachtwoord met "Wachtwoord vergeten". Extra gebruikers van een account en logins van contacten worden niet geïmporteerd; contacten worden adressen.',
        'Versleutelde gegevens worden nooit gelezen: wachtwoorden van services, kaart- en bankgegevens, antwoorden op beveiligingsvragen, transfercodes, tweestapsgeheimen en gatewaytokens.',
        'Elke factuurperiode van een product wordt een eigen Agovena-product, als concept. Setupkosten, prijzen per aantal van configureerbare opties, productaddons, bundels, eigen velden en promoties met prijsoverschrijving of gratis setup worden niet geïmporteerd.',
        'Services houden de accountnaam en server die ze hadden, en domeinen hun status en vervaldatum. Agovena beheert geïmporteerde servers nog niet en verlengt geïmporteerde domeinen nog niet bij een registrar.',
        'Offertes, affiliates, ticketnotities en -bijlagen, e-mailgeschiedenis en het activiteitenlog worden niet geïmporteerd.',
    ],
];
