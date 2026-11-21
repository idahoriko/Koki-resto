<?php

// On the server the app sits behind Traefik on a private Docker network and only sees plain HTTP.
it('builds https links from the proxy\'s forwarded headers', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.4'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'resto-staging.example.id', 'X-Forwarded-Port' => '443'])
        ->get('/persetujuan')
        ->assertHeader('Location', 'https://resto-staging.example.id/login');
});

it('ignores forwarded headers sent from outside the server', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'palsu.example.com'])
        ->get('/persetujuan')
        ->assertHeader('Location', 'http://localhost/login');
});
