<?php

declare(strict_types=1);

namespace ChitChat\Admin;

use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Config;
use ChitChat\Room\RoomAuthorization;
use PDO;
use RuntimeException;

/**
 * Who may use which Stewarding page (#456), for the Stewarding navigation, the rail and
 * the page guards (all via session.php's `stewarding`).
 *
 * The role-only rules (the two privacy reviews, system status, operational settings) are
 * the ones their APIs call, so they can't drift. The room-based parts of administration()
 * and moderationQueue() mirror checks that live in SQL elsewhere (ReportService's queue
 * access and review scope, RoomService's room lists): any owner or moderator row counts,
 * deleted rooms included, since admin.php is where an owner restores one. StewardAccessTest
 * and StewardingDataHttpTest pin that mirror.
 *
 * @phpstan-type Stewarding array{administration:bool, moderation:bool, direct_message_inspection:bool, revision_review:bool, system_status:bool, operational_settings:bool}
 */
final class StewardAccess
{
    /** Administration (admin.php): a global room manager, or the owner of a room. */
    public static function administration(AuthenticatedUser $actor, bool $ownsRoom): bool
    {
        return RoomAuthorization::canManageAnyRoom($actor) || $ownsRoom;
    }

    /** The moderation queue: a global moderator role, or the owner or a moderator of a room. */
    public static function moderationQueue(AuthenticatedUser $actor, bool $moderatesRoom): bool
    {
        return RoomAuthorization::canModerateAnyRoom($actor) || $moderatesRoom;
    }

    /** Direct-message inspection: the policy is on and the actor has its role. */
    public static function directMessageInspection(AuthenticatedUser $actor, Config $config): bool
    {
        return $config->directMessageInspectionEnabled
            && self::hasPolicyRole($actor, $config->directMessageInspectionRole);
    }

    /** Message revision review: the policy is on and the actor has its role. */
    public static function revisionReview(AuthenticatedUser $actor, Config $config): bool
    {
        return $config->messageRevisionReviewEnabled
            && self::hasPolicyRole($actor, $config->messageRevisionReviewRole);
    }

    /** A privacy policy's role: `super_admin` means only that; otherwise any user administrator. */
    public static function hasPolicyRole(AuthenticatedUser $actor, string $role): bool
    {
        return $role === 'super_admin' ? $actor->hasRole('super_admin') : $actor->canManageUsers();
    }

    /** System status: a user administrator. */
    public static function systemStatus(AuthenticatedUser $actor): bool
    {
        return $actor->canManageUsers();
    }

    /** Operational settings: a Super-Administrator. */
    public static function operationalSettings(AuthenticatedUser $actor): bool
    {
        return $actor->hasRole('super_admin');
    }

    /**
     * Every page's answer for a signed-in member; null for a guest. Room roles count in every
     * room, deleted ones included, as the queue and the room lists enforce them.
     *
     * @return Stewarding|null
     */
    public static function forUser(PDO $pdo, Config $config, AuthenticatedUser $actor): ?array
    {
        if ($actor->guest) {
            return null;
        }
        // Uses room_members_user (user_id, room_id).
        $statement = $pdo->prepare(<<<'SQL'
SELECT COALESCE(bool_or(membership.role = 'owner'), FALSE)::int AS owns_room,
       COALESCE(bool_or(membership.role IN ('owner', 'moderator')), FALSE)::int AS moderates_room
FROM room_members membership
WHERE membership.user_id = :user_id
  AND membership.role IN ('owner', 'moderator')
SQL);
        if ($statement === false || !$statement->execute(['user_id' => $actor->id])) {
            throw new RuntimeException('Unable to query room stewardship.');
        }
        $row = $statement->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Room stewardship is missing.');
        }

        return [
            'administration' => self::administration($actor, (int) $row['owns_room'] === 1),
            'moderation' => self::moderationQueue($actor, (int) $row['moderates_room'] === 1),
            'direct_message_inspection' => self::directMessageInspection($actor, $config),
            'revision_review' => self::revisionReview($actor, $config),
            'system_status' => self::systemStatus($actor),
            'operational_settings' => self::operationalSettings($actor),
        ];
    }
}
