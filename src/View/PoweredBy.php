<?php

declare(strict_types=1);
namespace ChitChat\View;

use ChitChat\Config;
use ChitChat\Theme\ThemePresentation;

/**
 * The small line at the bottom of each page: the installation's own
 * documents (community rules, privacy policy, legal notice) when it has
 * configured them, then the attribution. The attribution names the software
 * deliberately, independent of the installation's configured name.
 *
 * The sign-in screens also offer "Report an accessibility problem" (#219)
 * before the attribution: a hidden slot that accessibility-feedback.js fills
 * from session.php and shows, unless the operator switched the link off.
 *
 * Each item carries the separator after it, inside one inline-block, and items
 * are joined by a plain space (#485): a line breaks only between items, and a
 * separator never starts a line. Below 48rem the documents, the feedback link
 * and the attribution each take a line of their own (app.css).
 */
final class PoweredBy
{
    public const REPOSITORY_URL = 'https://github.com/Thiesi/ChitChat';

    /** Kept with the item before it; the non-breaking space keeps it off the next line. */
    public const SEPARATOR = '<span class="footer-separator" aria-hidden="true">&nbsp;·</span>';

    public static function html(?Config $config = null, bool $accessibilityFeedback = false): string
    {
        // One piece, so "Powered by" never parts from the mark and "ChitChat".
        $attribution = '<span class="footer-attribution">Powered by <a href="' . self::REPOSITORY_URL . '">ChitChat</a></span>';
        $documents = $config === null ? '' : PolicyLinks::footerHtml($config, separatorAfter: true);
        $feedback = $accessibilityFeedback ? self::feedbackSlot() . ' ' : '';
        // An installation theme's own line comes first, inside the same paragraph so every layout
        // keeps the two together (#462); ChitChat's documents stay where they are.
        $themeLine = $config === null ? '' : ThemeChrome::footerLine(ThemePresentation::current($config));
        if ($documents === '') {
            return '<p class="powered-by">' . $themeLine . $feedback . $attribution . '</p>';
        }

        return '<p class="powered-by">' . $themeLine . '<span class="footer-documents">' . $documents . '</span> '
            . $feedback . $attribution . '</p>';
    }

    /**
     * Footer items, each with the separator after it except the last (unless something follows
     * the group), joined by plain spaces so a line breaks only between them.
     *
     * @param list<string> $parts HTML, already escaped
     */
    public static function items(array $parts, bool $separatorAfterLast = false): string
    {
        $last = count($parts) - 1;
        $items = [];
        foreach ($parts as $index => $part) {
            $items[] = '<span class="footer-item">' . $part . ($index < $last || $separatorAfterLast ? self::SEPARATOR : '') . '</span>';
        }

        return implode(' ', $items);
    }

    /**
     * An empty, hidden slot: the browser puts the link and its separator, as one footer item,
     * before the attribution, so nothing of it is in the page while the link is off.
     */
    public static function feedbackSlot(): string
    {
        return '<span class="footer-feedback" data-accessibility-feedback data-feedback-separator hidden></span>';
    }
}
