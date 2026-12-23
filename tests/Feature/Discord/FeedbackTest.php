<?php

use App\Enums\AuditAction;
use App\Enums\ChannelPurpose;
use App\Enums\FeedbackKind;
use App\Http\Requests\FeedbackRequest;
use App\Jobs\RelayToOwner;
use App\Models\AuditEntry;
use App\Models\DiscordChannel;
use App\Models\Feedback;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use App\Services\AccountRemoval;
use App\Services\Terms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

require_once __DIR__.'/discord.php';

const A_PROBLEM = ['kind' => 'bug', 'text' => 'The list of kills stays empty.'];

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

function forum(string $locale = 'en'): DiscordChannel
{
    return DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create(['locale' => $locale]);
}

it('shows the page to a visitor who is not signed in, without a session', function (): void {
    config()->set('session.driver', 'database');

    $answer = $this->get('/feedback', ['Referer' => 'http://localhost/kills'])->assertOk();

    $answer->assertInertia(fn (Page $page) => $page->component('Feedback', false)
        ->where('auth', null)->where('page', '/kills')->where('signInWorks', true)->where('sent', false));
    expect($answer->headers->getCookies())->toBe([])->and(DB::table('sessions')->count())->toBe(0);
});

it('takes no feedback from somebody who is not signed in, and leads back to the form, which has kept the text', function (mixed $page, array $back): void {
    $this->post('/feedback', [...A_PROBLEM, 'page' => $page])->assertRedirect(route('feedback', $back));

    expect(Feedback::query()->count())->toBe(0);
})->with([
    'from a page' => ['/ships/RSI_Mantis', ['page' => '/ships/RSI_Mantis']], 'from nowhere' => [null, []], 'from another site' => ['//evil.example/', []],
    'from a list' => [['/kills'], []],
]);

it('takes no feedback from somebody who is banned', function (): void {
    $banned = User::factory()->create();
    $banned->forceFill(['banned_at' => now()])->save();

    $this->actingAs($banned)->post('/feedback', A_PROBLEM)->assertRedirect(route('account'))->assertSessionHas('error', 'banned');

    expect(Feedback::query()->count())->toBe(0);
});

it('brings somebody who signs in on the page back to it, with the page they were on before', function (string $before, array $after): void {
    Socialite::fake('discord', (new DiscordUser)->setRaw(['global_name' => 'Sample Vex'])->map(['id' => '200000000000000001', 'name' => 'sample.vex']));

    $this->get('/feedback/sign-in?page='.urlencode($before))->assertRedirect(route('sign-in.discord'));
    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('agree'));
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('feedback', $after));

    // Who is signed in already needs no Discord.
    $this->get('/feedback/sign-in?page='.urlencode($before))->assertRedirect(route('feedback', $after));
})->with([
    'a page of this site' => ['/ships/RSI_Mantis?page=2', ['page' => '/ships/RSI_Mantis?page=2']],
    'another site' => ['//evil.example/', []],
]);

it('knows the page somebody was on before', function (string $address, ?string $referer, ?string $page): void {
    $this->get($address, $referer === null ? [] : ['Referer' => $referer])->assertOk()
        ->assertInertia(fn (Page $shown) => $shown->where('page', $page));
})->with([
    'from the browser' => ['/feedback', 'http://localhost/kills/12?from=list', '/kills/12?from=list'],
    'from the front page' => ['/feedback', 'http://localhost/', '/'],
    'named in the address, which counts more' => ['/feedback?page=/ships/RSI_Mantis', 'http://localhost/kills', '/ships/RSI_Mantis'],
    'nothing' => ['/feedback', null, null],
    'only the address of the site' => ['/feedback', 'http://localhost', null],
    'the page itself' => ['/feedback', 'http://localhost/feedback?page=/kills', null],
    'the sign-in' => ['/feedback', 'http://localhost/sign-in', null],
    'another site' => ['/feedback', 'https://evil.example/kills', null],
    'another site that begins like this one' => ['/feedback', 'http://localhost.evil.example/kills', null],
    'another site behind two slashes' => ['/feedback', 'http://localhost//evil.example', null],
    'another site in the address' => ['/feedback?page=https://evil.example/', null, null],
    'another site in the address, without a scheme' => ['/feedback?page=//evil.example/', null, null],
    'another site in the address, with a backslash' => ['/feedback?page=/%5Cevil.example/', null, null],
    'a script in the address' => ['/feedback?page=javascript:alert(1)', null, null],
    'a list in the address' => ['/feedback?page[]=/kills', null, null],
]);

it('keeps what somebody writes, with what helps to answer it', function (): void {
    $user = User::factory()->create();
    Kill::factory()->create()->reports()->create([
        'user_id' => $user->id, 'role' => 'killer', 'key' => str_repeat('a', 64), 'payload' => ['app_version' => '0.6.2'],
    ]);

    $this->withHeader('User-Agent', 'Sample Browser/1.0');
    $this->actingAs($user)->post('/feedback', [...A_PROBLEM, 'page' => '/kills?page=2'])
        ->assertRedirect(route('feedback', ['page' => '/kills?page=2']))
        ->assertSessionHasNoErrors();

    $feedback = Feedback::query()->sole();
    expect($feedback)
        ->user_id->toBe($user->id)
        ->kind->toBe(FeedbackKind::Bug)
        ->text->toBe('The list of kills stays empty.')
        ->page->toBe('/kills?page=2')
        ->browser->toBe('Sample Browser/1.0')
        ->app_version->toBe('0.6.2')
        ->posted_at->toBeNull()
        ->and(AuditEntry::query()->sole())
        ->action->toBe(AuditAction::FeedbackSent)->account_id->toBe($user->id)->details->toBe(['feedback' => $feedback->id]);

    $this->get('/feedback?page=/kills')->assertInertia(fn (Page $page) => $page->where('sent', true)->where('page', '/kills'));
    $this->get('/feedback')->assertInertia(fn (Page $page) => $page->where('sent', false));
});

it('asks again when something is missing or does not fit', function (array $changes, string $field): void {
    $this->actingAs(User::factory()->create())->post('/feedback', [...A_PROBLEM, ...$changes])->assertSessionHasErrors($field);

    expect(Feedback::query()->count())->toBe(0);
})->with([
    'no text' => [['text' => ''], 'text'],
    'only blanks' => [['text' => "  \n  \n  "], 'text'],
    'hardly any text' => [['text' => 'Hm'], 'text'],
    'too much text' => [['text' => str_repeat('a', FeedbackRequest::MAX_LENGTH + 1)], 'text'],
    'a list for a text' => [['text' => ['a', 'b']], 'text'],
    'no kind' => [['kind' => null], 'kind'],
    'an unknown kind' => [['kind' => 'praise'], 'kind'],
]);

it('takes the text also when the page with it is none of this site', function (mixed $page): void {
    $this->actingAs(User::factory()->create())->post('/feedback', [...A_PROBLEM, 'page' => $page])
        ->assertRedirect(route('feedback'))->assertSessionHasNoErrors();

    expect(Feedback::query()->sole()->page)->toBeNull();
})->with([
    'another site' => 'https://evil.example/',
    'another site without a scheme' => '//evil.example',
    'far too long' => '/'.str_repeat('a', 300),
    'a list' => [['/kills']],
]);

it('takes only so much from one person in a day', function (): void {
    $this->freezeSecond();
    [$busy, $other] = User::factory()->count(2)->create()->all();
    $sent = 0;

    do {
        $answer = $this->actingAs($busy)->from('/feedback')->post('/feedback', A_PROBLEM);
        // Slowly enough for the limit on what one person sends in a minute.
        $this->travel(1)->minutes();
        $sent++;
    } while (session('error') !== 'feedback.too_many' && $sent < 100);

    $answer->assertRedirect('/feedback')->assertSessionHas('error', 'feedback.too_many');
    expect(Feedback::query()->count())->toBe($sent - 1);

    $this->actingAs($other)->post('/feedback', A_PROBLEM);
    expect($other->feedback()->count())->toBe(1);

    // A new account of the same person is no way around it.
    app(AccountRemoval::class)->remove($busy);
    $again = User::factory()->create(['discord_id' => $busy->discord_id]);
    $this->actingAs($again)->post('/feedback', A_PROBLEM)->assertSessionHas('error', 'feedback.too_many');
    expect($again->feedback()->count())->toBe(0);

    $this->travel(1)->day();
    $this->actingAs($again)->post('/feedback', A_PROBLEM);
    expect($again->feedback()->count())->toBe(1);
});

it('refuses many at once', function (): void {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());

    for ($sent = 0; $sent < 100 && ($answer = $this->post('/feedback', A_PROBLEM))->isRedirect(); $sent++) {
        // On to the next.
    }

    $answer->assertTooManyRequests();
    expect(Feedback::query()->count())->toBe($sent);
});

it('opens a thread in the forum at once, with links to the person, their pilots and the page', function (): void {
    fakeDiscord();
    $channel = forum();
    $user = User::factory()->create(['discord_id' => '200000000000000001', 'name' => 'sample_vex']);
    Player::factory()->for($user)->count(2)->sequence(['name' => 'Sample_Vex'], ['name' => 'Second-Pilot'])->create();
    Kill::factory()->create(['killer_id' => $user->players()->first()->id]);

    $this->withHeader('User-Agent', 'Sample Browser/1.0 (*x*)');
    $this->actingAs($user)->post('/feedback', ['kind' => 'idea', 'text' => "Show *all* ships\n\nof an organization.", 'page' => '/kills'])->assertRedirect();

    [$message] = messagesTo($channel);
    [$embed] = $message['embeds'];
    $texts = textsIn($message);
    $feedback = Feedback::query()->sole();

    expectDiscordTakes($message);
    expect($message['thread_name'])->toBe('Idea: Show *all* ships of an organization.')
        ->and(asShown($embed['description']))->toBe("Show *all* ships\n\nof an organization.")
        ->and(markupIn($embed['description']))->toBe('')
        ->and($message['allowed_mentions'])->toBe(['parse' => []])
        ->and($embed['footer']['text'])->toBe("Feedback {$feedback->id}")
        ->and($texts['0 From'])->toBe('sample\_vex (<@200000000000000001>)')
        ->and(linksIn($texts['0 Account']))->toBe([(string) $user->id => "http://localhost/admin/accounts/{$user->id}"])
        ->and(linksIn($texts['0 Pilots']))->toBe(['Sample_Vex' => 'http://localhost/players/Sample_Vex', 'Second-Pilot' => 'http://localhost/players/Second-Pilot'])
        ->and(linksIn($texts['0 Page']))->toBe(['/kills' => 'http://localhost/kills'])
        ->and(asShown($texts['0 Browser']))->toBe('Sample Browser/1.0 (*x*)')
        ->and($texts)->not->toHaveKey('0 App');

    // The number of the thread is that of the channel Discord says the message is in.
    expect($feedback)->posted_at->not->toBeNull()->thread_id->toBe('700000000000000001');
});

it('writes the thread in the language of whoever chose the forum, not of who wrote', function (): void {
    fakeDiscord();
    // A made-up language, so that the test needs to know no translation.
    trans()->addLines(['admin.post.bug' => 'Xproblem', 'admin.post.page' => 'Xpage'], 'xx');
    $channel = forum('xx');
    Feedback::factory()->create(['text' => 'Nothing works.']);

    RelayToOwner::dispatchSync();

    [$message] = messagesTo($channel);
    expect($message['thread_name'])->toBe('Xproblem: Nothing works.')
        ->and(textsIn($message))->toHaveKey('0 Xpage');
});

it('has every fact in the thread in each language', function (string $locale): void {
    fakeDiscord();
    forum($locale);
    $user = User::factory()->create();
    Player::factory()->for($user)->create();
    Feedback::factory()->for($user)->create();

    RelayToOwner::dispatchSync();

    // Two of them with the same name would be one.
    expect(messagesTo()[0]['embeds'][0]['fields'])->toHaveCount(6);
})->with(['en', 'de', 'es', 'fr', 'ko', 'ru', 'uk', 'zh-CN', 'zh-TW']);

it('keeps what somebody can write from doing harm in Discord', function (): void {
    fakeDiscord();
    forum();
    $user = User::factory()->create(['name' => MISCHIEVOUS_NAME]);
    Feedback::factory()->for($user)->create([
        'text' => "# Look\n".MISCHIEVOUS_NAME, 'browser' => MISCHIEVOUS_NAME, 'page' => '/kills](https://evil.example)[x](https://evil.example',
    ]);

    RelayToOwner::dispatchSync();

    [$message] = messagesTo();
    $texts = textsIn($message);
    $texts['0 From'] = str_replace(" (<@{$user->discord_id}>)", '', $texts['0 From'], $mentions);

    expect($mentions)->toBe(1)
        ->and(array_map(markupIn(...), $texts))->each->toBe('')
        ->and($message['allowed_mentions'])->toBe(['parse' => []]);

    foreach (linksIn(implode("\n", $texts)) as $address) {
        expect($address)->toStartWith('http://localhost/');
    }
});

it('fits the longest feedback into what Discord takes', function (string $text): void {
    fakeDiscord();
    $channel = forum();
    $user = User::factory()->create(['name' => str_repeat('_', 64)]);
    Player::factory()->for($user)->count(6)->sequence(fn ($sequence): array => ['name' => str_pad("P{$sequence->index}", 60, '_')])->create();
    $long = Feedback::factory()->for($user)->create([
        'text' => $text, 'page' => '/'.str_repeat('(', 250), 'browser' => str_repeat('_', 250), 'app_version' => str_repeat('1', 32),
    ]);

    RelayToOwner::dispatchSync();

    [$message] = messagesTo($channel);
    expectDiscordTakes($message);
    expect($long->fresh()->posted_at)->not->toBeNull()
        ->and($message['embeds'][0]['description'])->toStartWith(mb_substr($text, 0, 1) === '_' ? '\_\_' : mb_substr($text, 0, 1000));
})->with([
    'words' => [str_repeat('Words and words. ', 117)],
    'wide letters' => [str_repeat('站', FeedbackRequest::MAX_LENGTH)],
    'only signs' => [str_repeat('_', FeedbackRequest::MAX_LENGTH)],
]);

it('waits while no channel is set up, and then posts what waited, the oldest first and each once', function (): void {
    fakeDiscord();
    $user = User::factory()->create();

    foreach (['First thing', 'Second thing'] as $text) {
        $this->actingAs($user)->post('/feedback', ['kind' => 'bug', 'text' => $text])->assertSessionHasNoErrors();
    }

    Http::assertNothingSent();
    expect(Feedback::query()->whereNull('posted_at')->count())->toBe(2);

    $channel = forum();
    RelayToOwner::dispatchSync();
    RelayToOwner::dispatchSync();

    expect(array_column(messagesTo($channel), 'thread_name'))->toBe(['Problem: First thing', 'Problem: Second thing'])
        ->and(Feedback::query()->whereNull('posted_at')->count())->toBe(0);
});

it('thanks the person also when Discord is away, and posts the feedback once when it is back', function (Closure $trouble): void {
    $isAway = true;
    fakeDiscord(post: function () use (&$isAway, $trouble) {
        return $isAway ? $trouble() : Http::response(['id' => '1', 'channel_id' => '700000000000000002']);
    });
    $channel = forum();

    $this->actingAs(User::factory()->create())->post('/feedback', A_PROBLEM)->assertRedirect(route('feedback'))->assertSessionHas('feedback_sent', true);
    expect(Feedback::query()->sole()->posted_at)->toBeNull()->and($channel->fresh()->failure)->toBeNull();

    $isAway = false;
    $this->travel(2)->minutes();
    RelayToOwner::dispatchSync();
    RelayToOwner::dispatchSync();

    expect(messagesTo())->toHaveCount(2)
        ->and(Feedback::query()->sole())->posted_at->not->toBeNull()->thread_id->toBe('700000000000000002');
})->with([
    'no answer' => [fn () => Http::failedConnection()],
    'trouble at Discord' => [fn () => Http::response('Bad gateway', 502)],
    'too many requests' => [fn () => Http::response(['message' => 'You are being rate limited.', 'retry_after' => 3.2, 'global' => false], 429)],
]);

it('goes on where it stopped when Discord goes away in the middle', function (): void {
    fakeDiscord(post: Http::sequence()->push(['id' => '1'])->push('Bad gateway', 502)->whenEmpty(Http::response(['id' => '2'])));
    forum();
    Feedback::factory()->count(3)->sequence(['text' => 'First thing'], ['text' => 'Second thing'], ['text' => 'Third thing'])->create();

    RelayToOwner::dispatchSync();
    expect(Feedback::query()->whereNotNull('posted_at')->pluck('text')->all())->toBe(['First thing']);

    $this->travel(2)->minutes();
    RelayToOwner::dispatchSync();

    expect(array_column(messagesTo(), 'thread_name'))->toBe(['Problem: First thing', 'Problem: Second thing', 'Problem: Second thing', 'Problem: Third thing'])
        ->and(Feedback::query()->whereNull('posted_at')->count())->toBe(0);
});

it('keeps feedback for the next forum when this one takes no more', function (int $status, int $code): void {
    fakeDiscord(post: Http::response(['message' => 'No', 'code' => $code], $status));
    $channel = forum();

    $this->actingAs(User::factory()->create())->post('/feedback', A_PROBLEM)->assertRedirect(route('feedback'));
    RelayToOwner::dispatchSync();

    expect(messagesTo())->toHaveCount(1)
        ->and($channel->fresh()->failure)->not->toBeNull()
        ->and(Feedback::query()->sole()->posted_at)->toBeNull();
})->with(['the webhook is gone' => [404, 10015], 'it is no forum' => [400, 220003], 'it wants a tag' => [400, 40067]]);

it('asks for one run at a time, or two would post the same', function (): void {
    Queue::fake();
    forum();
    $user = User::factory()->create();

    $this->actingAs($user)->post('/feedback', A_PROBLEM);
    $this->actingAs($user)->post('/feedback', A_PROBLEM);

    Queue::assertPushed(RelayToOwner::class, 1);
    expect(Feedback::query()->count())->toBe(2);
});
