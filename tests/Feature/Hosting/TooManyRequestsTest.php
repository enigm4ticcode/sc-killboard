<?php

beforeEach(function (): void {
    $this->withoutVite();
    $this->freezeTime();
});

/**
 * Opens the sign-in page as often as one visitor may within a minute (RateLimitServiceProvider), so that the next
 * request is refused.
 */
function useUpTheSignInLimit(): void
{
    foreach (range(1, 10) as $visit) {
        test()->get('/sign-in')->assertOk();
    }
}

it('refuses a page load with a small page that says what happened and what to do', function (): void {
    useUpTheSignInLimit();

    $this->get('/sign-in?from=app')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', 60)
        ->assertHeader('X-RateLimit-Limit', 10)
        ->assertHeader('X-RateLimit-Remaining', 0)
        ->assertSee('<html lang="en"', false)
        ->assertSee('<h1', false)
        ->assertSeeInOrder(['Too fast', 'That was a lot of requests. Wait a minute, then try again.', 'Try again'])
        ->assertSee('href="http://localhost/sign-in?from=app"', false)
        ->assertSee('This site is not endorsed by or affiliated with the Cloud Imperium or Roberts Space Industries')
        ->assertDontSee('data-page', false)
        // Every text has got its values.
        ->assertSee(config('killboard.author.name'))
        ->assertDontSee('{');
});

it('refuses in the language the visitor picked', function (): void {
    useUpTheSignInLimit();

    $this->withUnencryptedCookie('locale', 'de')->get('/sign-in')
        ->assertTooManyRequests()
        ->assertSee('<html lang="de"', false)
        ->assertSeeInOrder(['Zu schnell', 'Warte eine Minute und versuch es dann noch einmal.', 'Noch einmal versuchen']);
});

it('needs nothing the content security policy could block: no script, no style sheet, only the logo from the site itself', function (): void {
    useUpTheSignInLimit();

    $page = $this->get('/sign-in')
        ->assertTooManyRequests()
        ->assertHeader('Content-Security-Policy')
        ->assertDontSee(['<script', '<style', '<link', 'url('], false);

    preg_match_all('/\bsrc(?:set)?=["\']?([^"\'\s>]+)/', $page->getContent(), $files);

    expect($files[1])->toBe(['/images/made-by-the-community.webp']);
});

it('carries the logo of a fan site with the notice, as every page does', function (): void {
    useUpTheSignInLimit();

    $this->get('/sign-in')
        ->assertTooManyRequests()
        ->assertSeeInOrder([
            '<img src="/images/made-by-the-community.webp" alt="Star Citizen, made by the community"',
            'This site is not endorsed by or affiliated with the Cloud Imperium or Roberts Space Industries',
        ], false);

    expect(public_path('images/made-by-the-community.webp'))->toBeFile();
});

it('tells the browser that one address has two answers, so it never shows the Inertia answer as a page', function (): void {
    useUpTheSignInLimit();

    $this->get('/sign-in')->assertTooManyRequests()->assertHeader('Vary', 'X-Inertia');
    $this->get('/sign-in', ['X-Inertia' => 'true'])->assertTooManyRequests()->assertHeader('Vary', 'X-Inertia');
});

it('still answers a page that is already open with the Inertia error page', function (): void {
    useUpTheSignInLimit();

    $this->get('/sign-in?from=app', ['X-Inertia' => 'true'])
        ->assertTooManyRequests()
        ->assertHeader('X-Inertia', 'true')
        ->assertHeader('Retry-After', 60)
        ->assertJsonPath('component', 'ErrorPage')
        ->assertJsonPath('props.status', 429)
        ->assertJsonPath('props.again', '/sign-in?from=app')
        ->assertJsonPath('props.messages', fn (array $messages): bool => $messages['error.429_title'] === 'Too fast');
});
