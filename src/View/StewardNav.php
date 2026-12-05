<?php

declare(strict_types=1);
namespace ChitChat\View;

use InvalidArgumentException;

/**
 * The navigation between the Stewarding pages (#456). Every item starts hidden;
 * shell.js shows the ones session.php's `stewarding` allows (the server's rule for
 * each page, StewardAccess), always the current page's, and the bar only once two
 * or more items show. The keys are `stewarding`'s.
 */
final class StewardNav
{
    /** People first, then the system pages. */
    private const PAGES = [
        'administration' => ['href' => '/admin.php', 'label' => 'Administration'],
        'moderation' => ['href' => '/moderation.php', 'label' => 'Moderation queue'],
        'direct_message_inspection' => ['href' => '/admin-messages.php', 'label' => 'DM inspection'],
        'revision_review' => ['href' => '/admin-message-revisions.php', 'label' => 'Revision review'],
        'system_status' => ['href' => '/admin-status.php', 'label' => 'System status'],
        'operational_settings' => ['href' => '/admin-settings.php', 'label' => 'Operational settings'],
    ];

    public static function html(string $current): string
    {
        if (!isset(self::PAGES[$current])) {
            throw new InvalidArgumentException('Unknown Stewarding page.');
        }
        $items = '';
        foreach (self::PAGES as $page => ['href' => $href, 'label' => $label]) {
            $currentAttribute = $page === $current ? ' aria-current="page"' : '';
            $items .= "\n    <li data-steward-page=\"{$page}\" hidden><a href=\"{$href}\"{$currentAttribute}>{$label}</a></li>";
        }

        return "<nav class=\"steward-nav\" aria-label=\"Stewarding\" hidden>\n  <ul>{$items}\n  </ul>\n</nav>\n";
    }
}
