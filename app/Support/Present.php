<?php

namespace App\Support;

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;

/**
 * Turns models into the plain arrays the pages receive (resources/js/types/models.ts; keep the two in
 * step). Everything built here is public and may be cached, so account, Discord and game ids never appear.
 * Relations have to be loaded already; Board::KILL_RELATIONS lists what a kill needs.
 */
final class Present
{
    /**
     * @return array{id: int, name: string, url: string, manufacturer: string|null, kind: string, length: float|null, beam: float|null, image: array{small: string, large: string}|null}
     */
    public static function ship(Ship $ship): array
    {
        return [
            'id' => $ship->id,
            'name' => $ship->name,
            'url' => route('ships.show', ($ship->listedAs ?? $ship)->class_name, absolute: false),
            'manufacturer' => $ship->manufacturer_name,
            'kind' => $ship->kind->value,
            'length' => $ship->length,
            'beam' => $ship->beam,
            'image' => self::shipImage($ship->image_hash ?? $ship->baseShip?->image_hash),
        ];
    }

    /**
     * @return array{name: string, sid: string, url: string, icon: string|null}
     */
    public static function organization(Organization $organization): array
    {
        return [
            'name' => $organization->name,
            'sid' => $organization->spectrum_id,
            'url' => route('organizations.show', $organization->spectrum_id, absolute: false),
            'icon' => $organization->icon,
        ];
    }

    /**
     * @return array{name: string, url: string, avatar: string|null, verified: bool, organization: array<string, mixed>|null}
     */
    public static function pilot(Player $player): array
    {
        return [
            'name' => $player->name,
            'url' => route('players.show', $player->name, absolute: false),
            'avatar' => $player->avatar,
            'verified' => $player->verified_at !== null,
            'organization' => $player->organization === null ? null : self::organization($player->organization),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function kill(Kill $kill): array
    {
        return [
            'id' => $kill->id,
            'url' => route('kills.show', $kill->id, absolute: false),
            'destroyedAt' => $kill->destroyed_at->toIso8601ZuluString('millisecond'),
            'ship' => self::ship($kill->ship),
            'killer' => $kill->killer === null ? null : self::pilot($kill->killer),
            'killerShip' => $kill->killerShip === null ? null : self::ship($kill->killerShip),
            'victim' => $kill->victim === null ? null : self::pilot($kill->victim),
            'ownLoss' => $kill->is_own_loss,
            'reason' => $kill->reason,
            'system' => $kill->system,
            // A place has a page once a player destroyed another one there, which an own loss says nothing about.
            'systemUrl' => $kill->is_own_loss ? null : self::placeUrl($kill->system),
            'place' => $kill->place,
            'placeUrl' => $kill->is_own_loss || $kill->place === null ? null : self::placeUrl($kill->system, $kill->place),
            'testServer' => in_array($kill->environment, Kill::REAL_SERVERS, true) ? null : $kill->environment,
            'reports' => $kill->reports_count,
        ];
    }

    /**
     * @return array{system: string|null, place: string, url: string|null, kills: int}
     */
    public static function rankedPlace(?string $system, string $place, int $kills): array
    {
        return ['system' => $system, 'place' => $place, 'url' => self::placeUrl($system, $place), 'kills' => $kills];
    }

    /**
     * The page of a star system or of a place in it. The system is part of the address because two systems
     * can have a place of the same name; a place in an unknown system has no page.
     */
    public static function placeUrl(?string $system, ?string $place = null): ?string
    {
        return match (true) {
            $system === null => null,
            $place === null => route('systems.show', $system, absolute: false),
            default => route('places.show', [$system, $place], absolute: false),
        };
    }

    /**
     * @return array{ship: array<string, mixed>, count: int}
     */
    public static function shipCount(Ship $ship, int $count): array
    {
        return ['ship' => self::ship($ship), 'count' => $count];
    }

    /**
     * The newest Windows app; both fields are null until the first release is published.
     *
     * @return array{version: string|null, url: string|null}
     */
    public static function release(): array
    {
        return [
            'version' => config('killboard.app.version'),
            'url' => config('killboard.app.download_url'),
        ];
    }

    /**
     * @return array{small: string, large: string}|null
     */
    private static function shipImage(?string $hash): ?array
    {
        if ($hash === null) {
            return null;
        }

        return [
            'small' => route('ship-images.show', "{$hash}-small.webp", absolute: false),
            'large' => route('ship-images.show', "{$hash}-large.webp", absolute: false),
        ];
    }
}
