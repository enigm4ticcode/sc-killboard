<?php

use App\Enums\AgreedIn;
use App\Models\TermsAgreement;
use App\Models\User;
use App\Services\Terms;

/*
| Somebody agrees to the terms of use in the app before it reads or sends anything. The app tells the site, which keeps
| the proof and takes no kills without it.
*/

function appOf(User $user): string
{
    return $user->createToken('Test-PC', ['report-kills'])->plainTextToken;
}

it('writes down what somebody agreed to in the app', function (): void {
    $user = User::factory()->hasNotAgreed()->create();
    $this->withToken(appOf($user))->withHeader('Accept-Language', 'fr');

    $this->getJson('/api/app/v1/session')->assertOk()->assertJsonPath('terms', ['version' => Terms::version(), 'agreed' => false]);
    foreach (range(1, 2) as $time) {
        $this->postJson('/api/app/v1/terms', ['version' => Terms::version(), 'app_version' => '0.7.0'])
            ->assertOk()->assertExactJson(['terms' => ['version' => Terms::version(), 'agreed' => true]]);
    }
    $this->getJson('/api/app/v1/session')->assertJsonPath('terms.agreed', true);

    expect(TermsAgreement::query()->sole())
        ->user_id->toBe($user->id)->given_in->toBe(AgreedIn::App)->app_version->toBe('0.7.0')->version->toBe(Terms::version())->locale->toBe('fr');
});

it('does not take an answer to earlier terms for one to these', function (): void {
    $user = User::factory()->hasNotAgreed()->create();

    $this->withToken(appOf($user))->postJson('/api/app/v1/terms', ['version' => '2026-01-01', 'app_version' => '0.7.0'])
        ->assertOk()->assertExactJson(['terms' => ['version' => Terms::version(), 'agreed' => false]]);

    expect(TermsAgreement::query()->count())->toBe(0);
});

it('refuses an answer that says nothing', function (array $answer): void {
    $this->withToken(appOf(User::factory()->hasNotAgreed()->create()))->postJson('/api/app/v1/terms', $answer)->assertUnprocessable();

    expect(TermsAgreement::query()->count())->toBe(0);
})->with([
    'no version of the terms' => [['app_version' => '0.7.0']],
    'something else' => [['version' => 'yes', 'app_version' => '0.7.0']],
    'no version of the app' => [['version' => '2026-12-23']],
]);

it('takes it only from an app that is connected', function (): void {
    $this->postJson('/api/app/v1/terms', ['version' => Terms::version(), 'app_version' => '0.7.0'])->assertUnauthorized();
});
