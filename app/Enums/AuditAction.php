<?php

namespace App\Enums;

/**
 * What the log keeps (App\Services\Audit\AuditLog). App\Services\Audit\AuditText says each of them in words.
 */
enum AuditAction: string
{
    case AccountCreated = 'account.created';
    case AccountDeleted = 'account.deleted';
    case AccountBanned = 'account.banned';
    case AccountUnbanned = 'account.unbanned';
    case AccountProtected = 'account.protected';
    case AccountUnprotected = 'account.unprotected';
    case AdminAdded = 'admin.added';
    case AdminRemoved = 'admin.removed';
    case AdminSignedIn = 'admin.signed_in';
    case AppConnected = 'app.connected';
    case AppDisconnected = 'app.disconnected';
    case PilotVerified = 'pilot.verified';
    case PilotFromBanned = 'pilot.from_banned';
    case PilotReleased = 'pilot.released';
    case PilotRemoved = 'pilot.removed';
    case ReportsRemoved = 'reports.removed';
    case KillsRemoved = 'kills.removed';
    case FeedbackSent = 'feedback.sent';
    case ChannelAdded = 'channel.added';
    case ChannelRemoved = 'channel.removed';
    case ChannelJoined = 'channel.joined';
    case ChannelLeft = 'channel.left';
    case ChannelTakenOver = 'channel.taken_over';
}
