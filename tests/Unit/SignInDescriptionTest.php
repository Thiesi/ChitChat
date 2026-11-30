<?php

declare(strict_types=1);
namespace ChitChat\Tests\Unit;

use ChitChat\Admin\SignInDescriptionService;
use ChitChat\Http\ApiException;
use ChitChat\View\SignInDescription;
use PHPUnit\Framework\TestCase;

/** The sign-in page's description (#429): normalising, paragraphs, and the escaped markup. */
final class SignInDescriptionTest extends TestCase
{
    public function testLineEndingsAreNormalisedAndTheTextTrimmed(): void
    {
        self::assertSame("One\nTwo\n\nThree", SignInDescriptionService::normalize("  \r\nOne\r\nTwo\r\rThree \n\t "));
        self::assertNull(SignInDescriptionService::normalize(" \r\n\t "));
        self::assertNull(SignInDescriptionService::normalize(null));
        // Characters, not bytes: 1000 umlauts are 2000 bytes and still fit.
        self::assertSame(str_repeat('ä', 1000), SignInDescriptionService::normalize(str_repeat('ä', 1000)));
    }

    public function testOverlongInvalidOrControlCharacterTextIsRefused(): void
    {
        foreach ([str_repeat('a', 1001), "\xC3\x28", "Bell\x07", "Zero\u{200B}width", "Line\u{2028}separator", "Null\x00"] as $text) {
            try {
                SignInDescriptionService::normalize($text);
                self::fail('Expected a validation error for ' . bin2hex($text));
            } catch (ApiException $exception) {
                self::assertSame('validation_error', $exception->errorCode);
            }
        }
        // A tab inside the text is fine.
        self::assertSame("Tab\there", SignInDescriptionService::normalize("Tab\there"));
        $this->expectException(ApiException::class);
        SignInDescriptionService::language('fr');
    }

    public function testBlankLinesSeparateParagraphsAndSingleBreaksStayInside(): void
    {
        self::assertSame(
            [['First line', 'second line'], ['Next paragraph'], ['After a line of spaces']],
            SignInDescriptionService::paragraphs("First line\nsecond line\n\n\nNext paragraph\n  \t \nAfter a line of spaces"),
        );
    }

    public function testThePublicFormIsNullWithoutADescription(): void
    {
        self::assertSame(['sign_in_description' => null, 'sign_in_description_lang' => null], SignInDescriptionService::toPublic(null));
        self::assertSame(['sign_in_description' => "Hallo\n\nWelt", 'sign_in_description_lang' => 'de'],
            SignInDescriptionService::toPublic(['text' => "Hallo\n\nWelt", 'lang' => 'de']));
    }

    public function testTheMarkupIsEscapedWithItsOwnLanguage(): void
    {
        self::assertSame('', SignInDescription::html(null, 'TalkSquare'));
        $html = SignInDescription::html(['text' => "Run by <b>us</b> & \"friends\"\nsince 2026.\n\n<script>alert(1)</script>", 'lang' => 'de'], 'Talk&amp;Square');
        self::assertSame(
            '<section class="auth-description" aria-labelledby="auth-description-title">'
            . '<h2 id="auth-description-title" class="auth-description-title">About Talk&amp;Square</h2>'
            . '<div class="auth-description-text" lang="de">'
            . '<p>Run by &lt;b&gt;us&lt;/b&gt; &amp; &quot;friends&quot;<br>since 2026.</p>'
            . '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>'
            . '</div></section>',
            $html,
        );
        // An unknown stored language can't reach the attribute.
        self::assertStringContainsString('lang="en"', SignInDescription::html(['text' => 'Hi', 'lang' => '"><x'], 'X'));
    }
}
