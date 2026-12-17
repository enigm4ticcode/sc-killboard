<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

it('keeps the values of a failed query out of the log', function (): void {
    Log::spy();

    try {
        DB::select('select * from nothing_here where name = ?', ['a-secret']);
    } catch (QueryException $exception) {
        report($exception);
    }

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'a-secret')
        && str_contains($context['query'], 'nothing_here'));
});
