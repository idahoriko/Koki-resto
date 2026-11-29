<?php

it('sends the root page to the back office home, which asks guests to log in', function () {
    $this->get('/')->assertRedirect('/dashboard');
    $this->get('/dashboard')->assertRedirect('/login');
});

it('answers the health check used by the container', function () {
    $this->get('/up')->assertOk();
});
