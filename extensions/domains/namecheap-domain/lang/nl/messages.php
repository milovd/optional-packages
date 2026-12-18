<?php

return [
    'settings' => [
        'api_user' => 'Namecheap API-gebruiker',
        'api_user_help' => 'De API-gebruiker die toegang heeft tot dit Namecheap-account.',
        'api_key' => 'Namecheap API-sleutel',
        'api_key_help' => 'Versleuteld opgeslagen en na opslaan niet opnieuw getoond.',
        'username' => 'Namecheap-accountgebruikersnaam',
        'username_help' => 'De Namecheap-gebruikersnaam voor API-aanvragen.',
        'client_ip' => 'Toegestane client-IP',
        'client_ip_help' => 'Het publieke IPv4-adres van deze server, toegestaan in de Namecheap API-instellingen. Namecheap accepteert alleen IPv4.',
        'sandbox' => 'Namecheap-sandbox gebruiken',
        'sandbox_help' => 'Stuurt verzoeken naar api.sandbox.namecheap.com, voor een Namecheap-sandboxaccount. Zet uit voor echte registraties.',
    ],
    'health' => [
        'ok' => 'Namecheap accepteerde de inloggegevens en beantwoordde een beschikbaarheidscontrole.',
        'unavailable' => 'Namecheap is niet geconfigureerd of weigerde het verzoek. Controleer de inloggegevens en het toegestane IP-adres.',
    ],
];
