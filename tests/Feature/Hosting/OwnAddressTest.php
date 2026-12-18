<?php

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('app.url', 'https://killboard.example');
    config()->set('killboard.other_hosts', ['www.killboard.example', 'old.example']);
});

it('sends visitors of another address to the same page at the real one', function (): void {
    $this->get('https://www.killboard.example/connect?code=KRT-4827')
        ->assertMovedPermanently()
        ->assertRedirect('https://killboard.example/connect?code=KRT-4827');
});

it('stays at the real address, and at any that is not listed', function (string $host): void {
    $this->get("https://{$host}/legal")->assertOk();
})->with(['killboard.example', 'localhost']);

it('keeps answering the app and the health checks everywhere', function (): void {
    $this->getJson('https://old.example/api/app/v1/session')->assertUnauthorized();
    $this->get('https://old.example/up')->assertOk();
});
