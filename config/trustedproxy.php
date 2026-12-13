<?php

// TRUST_PROXY=1 bila website berada di belakang proxy/hosting HTTPS (Cloudflare, Nginx, dll.),
// agar IP pembeli dan status HTTPS terbaca benar (untuk pembatasan & cookie Secure).
return [
    'proxies' => in_array(env('TRUST_PROXY', '0'), ['1', 'true', true, 1], true) ? '*' : null,
];
