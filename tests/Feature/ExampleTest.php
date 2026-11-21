<?php

it('sends the root page to the back office inbox, which asks guests to log in', function () {
    $this->get('/')->assertRedirect('/persetujuan');
    $this->get('/persetujuan')->assertRedirect('/login');
});

it('answers the health check used by the container', function () {
    $this->get('/up')->assertOk();
});
