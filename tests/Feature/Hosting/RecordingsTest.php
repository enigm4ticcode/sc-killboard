<?php

use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\Records\OutgoingRequest;

/**
 * What the recordings, which another company keeps, have in place of an address the site has asked.
 */
function recordedAddress(string $url): string
{
    $record = new OutgoingRequest('POST', $url, 1, 1, 1, 200);
    $nightwatch = Nightwatch::getFacadeRoot();

    foreach ((fn (): array => $this->redactOutgoingRequestCallbacks)->call($nightwatch) as $redact) {
        $redact($record);
    }

    return $record->url;
}

it('leaves the secret of a webhook, and what stands behind a question mark, out of the recordings', function (string $asked, string $recorded): void {
    expect(recordedAddress($asked))->toBe($recorded);
})->with([
    'a webhook' => ['https://discord.com/api/v10/webhooks/300000000000000001/made-up-secret?wait=true', 'https://discord.com/'],
    'another site' => ['https://robertsspaceindustries.com/citizens/Sample_Vex?code=made-up', 'https://robertsspaceindustries.com/citizens/Sample_Vex'],
]);
