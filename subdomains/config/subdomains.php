<?php

return [
    'token' => env('SUBDOMAINS_CLOUDFLARE_TOKEN', env('CLOUDFLARE_TOKEN')),
    'subdomain_blacklist' => env('SUBDOMAINS_BLACKLIST', 'www,panel,node,billing,client'),
    'display_srv_address' => env('SUBDOMAINS_DISPLAY_SRV_ADDRESS', false),
];
