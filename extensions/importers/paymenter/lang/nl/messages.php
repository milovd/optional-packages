<?php

return [
    'label' => 'Paymenter',
    'description' => 'Klanten, catalogus, orders, facturen met betalingen, tegoed, services, tickets en kortingscodes uit een Paymenter-database, alleen-lezen.',

    'fields' => [
        'host' => 'Databaseserver',
        'host_help' => 'De MySQL- of MariaDB-server van je Paymenter-installatie. Gebruik 127.0.0.1 met een SSH-tunnel als de database niet bereikbaar is vanaf deze server.',
        'port' => 'Poort',
        'database' => 'Databasenaam',
        'username' => 'Databasegebruiker',
        'username_help' => 'Maak een gebruiker die alleen mag lezen (GRANT SELECT). De importer schrijft nooit en waarschuwt als de gebruiker dat wel kan.',
        'password' => 'Databasewachtwoord',
    ],

    'check' => [
        'ok' => 'Alleen-lezen verbonden met een Paymenter-database.',
        'schema' => 'databaseschema van :date',
        'not_paymenter' => 'Deze database lijkt geen ondersteunde Paymenter-database. Ontbreekt: :tables.',
        'write_privileges' => 'Deze databasegebruiker mag ook gegevens wijzigen (:privileges). De importer leest alleen, maar een gebruiker met alleen SELECT is veiliger.',
        'newer' => 'Deze Paymenter is nieuwer dan :version, de versie waarmee deze importer getest is. Controleer de proefimport zorgvuldig.',
    ],

    'errors' => [
        'connect' => 'Kon geen verbinding maken met de database. Controleer server, poort, databasenaam, gebruiker en wachtwoord, en of deze server de database mag bereiken.',
        'details' => 'Vul een geldige server, poort en databasenaam in.',
        'driver' => 'Deze server kan geen verbinding maken met MySQL of MariaDB: de PHP-extensie pdo_mysql ontbreekt.',
        'read_only' => 'De database aanvaardde geen alleen-lezen-sessie, dus er is niets gelezen.',
        'query' => 'Lezen uit de Paymenter-database is mislukt. Misschien is de database veranderd of mag de gebruiker niet elke tabel lezen.',
        'closed' => 'De verbinding met de Paymenter-database is al gesloten.',
    ],

    'warnings' => [
        'product_without_plan' => 'Het product heeft in de bron geen plan (prijs) en is niet geïmporteerd.',
        'order_without_services' => 'De order heeft in de bron geen services en is niet geïmporteerd.',
        'coupon_type' => 'De kortingscode heeft een type dat deze winkel niet kent en is niet geïmporteerd.',
        'coupon_fraction' => 'De kortingscode is een percentage met decimalen, wat deze winkel niet ondersteunt; ze is niet geïmporteerd.',
        'option_price_missing' => 'Een optiewaarde heeft in de bron geen prijs voor de factuurperiode van dit plan; ze kost hier niets tot je een prijs instelt.',
    ],

    'plans' => [
        'once' => 'Eenmalig',
        'day' => 'Dagelijks|Elke :count dagen',
        'week' => 'Wekelijks|Elke :count weken',
        'month' => 'Maandelijks|Elke :count maanden',
        'year' => 'Jaarlijks|Elke :count jaar',
        'hour' => 'Per uur|Elke :count uur',
    ],

    'limitations' => [
        'Staffaccounts uit Paymenter worden alleen klant, zonder hun wachtwoord; staff en rollen worden niet geïmporteerd.',
        'Wachtwoorden blijven behouden als Paymenter een bcrypt-hash bewaarde, zoals standaard; andere klanten kiezen een nieuw wachtwoord via "Wachtwoord vergeten".',
        'Elk plan van een product wordt een eigen Agovena-product, als concept. Setupkosten en uurplannen bestaan niet in Agovena en worden gemeld.',
        'Configurable options houden hun prijs voor de overeenkomende factuurperiode; opties zonder prijs voor die periode kosten niets.',
        'Credit- en debetnota\'s die Paymenter voor een factuur maakte, worden gemeld maar niet geïmporteerd. Bijlagen van tickets en e-mailgeschiedenis worden niet geïmporteerd.',
        'Services houden de referentie die hun serverintegratie gebruikt (het service-id), dus de servers blijven draaien. Agovena beheert geïmporteerde servers nog niet.',
    ],
];
