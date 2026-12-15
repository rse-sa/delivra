<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Digest\Notifications\DigestNotification;
use RSE\Delivra\Facades\Digest;
use RSE\Delivra\Facades\InApp;
use Symfony\Component\Mime\Email;

class DigestMailTest extends DigestTestCase
{
    public function test_one_line_uses_its_title_as_the_subject(): void
    {
        $mail = $this->mailWith($this->line('Lease'));

        $this->assertSame('Lease expires soon', $mail->getSubject());
        $this->assertStringContainsString('You have 1 update', $mail->getHtmlBody());
    }

    public function test_many_lines_are_grouped_by_category_newest_first(): void
    {
        $mail = $this->mailWith(
            $this->line('Comment', 'comments'),
            $this->line('Uncategorized', null),
            $this->line('Older'),
            $this->line('Newer'),
        );

        $this->assertSame('You have 4 updates', $mail->getSubject());

        // config order, then everything without a label under "Other"
        $this->assertOrder($mail->getHtmlBody(), ['Expiring documents', 'Newer expires', 'Older expires', 'Comments', 'Comment expires', 'Other', 'Uncategorized expires']);
        $this->assertOrder($mail->getTextBody(), ['Expiring documents', 'Newer expires', 'Older expires', 'Comments', 'Comment expires', 'Other', 'Uncategorized expires']);
    }

    public function test_there_are_no_headings_when_no_category_has_a_label(): void
    {
        $mail = $this->mailWith($this->line('One', null), $this->line('Two', 'unlisted'));

        $this->assertStringNotContainsString('Other', $mail->getHtmlBody());
    }

    public function test_a_line_shows_body_time_and_link(): void
    {
        InApp::timezoneUsing(fn () => 'Asia/Riyadh');

        $mail = $this->mailWith($this->line()
            ->body('notifications.expiring_body', ['date' => InApp::date('2026-12-20')])
            ->route('documents.show', ['document' => 7]));

        foreach ([$mail->getHtmlBody(), $mail->getTextBody()] as $content) {
            $this->assertStringContainsString('Due 20 December 2026', $content);
            $this->assertStringContainsString('http://localhost/documents/7', $content);
        }

        $this->assertStringContainsString('>Tuesday<', $mail->getHtmlBody());
        $this->assertStringContainsString('15 December 2026, 1:20 pm', $mail->getTextBody());
    }

    public static function ages(): array
    {
        return [
            'today'           => ['2026-12-21 06:30:00', '>9:30 am<'],
            // 22:30 UTC on the 19th is already the 20th in Riyadh
            'yesterday there' => ['2026-12-19 22:30:00', '>Yesterday<'],
            'this week'       => ['2026-12-19 12:00:00', '>Saturday<'],
            'older'           => ['2026-12-14 12:00:00', '>14 December<'],
        ];
    }

    #[DataProvider('ages')]
    public function test_the_time_of_a_line_is_short(string $createdAt, string $expected): void
    {
        InApp::timezoneUsing(fn () => 'Asia/Riyadh');
        $user = $this->user();

        Carbon::setTestNow($createdAt);
        $user->notify(new LineNotification($this->line()));
        DigestItem::query()->update(['send_at' => now()]);

        Carbon::setTestNow('2026-12-21 08:00:00');
        $this->sendDigests();

        $this->assertStringContainsString($expected, $this->mails()->sole()->getHtmlBody());
    }

    public function test_the_app_sets_the_link_color(): void
    {
        config(['delivra.digest.color' => '#00594F']);

        $html = $this->mailWith($this->line()->route('documents.show', ['document' => 7]))->getHtmlBody();

        $this->assertMatchesRegularExpression('/<a href="http:\/\/localhost\/documents\/7"[^>]*color: ?#00594F/', $html);
    }

    public function test_a_removed_route_leaves_the_line_without_a_link(): void
    {
        $mail = $this->mailWith($this->line()->route('documents.removed'));

        $this->assertStringContainsString('Lease expires soon', $mail->getHtmlBody());
    }

    public function test_arabic_reads_right_to_left_in_the_readers_language(): void
    {
        $mail = $this->mailFor(['locale' => 'ar'], $this->line('عقد الإيجار'), $this->line('السجل التجاري'));

        $this->assertSame('لديك إشعاران', $mail->getSubject());
        $this->assertStringContainsString('dir="rtl"', $mail->getHtmlBody());
        $this->assertStringContainsString('ينتهي المستند عقد الإيجار قريبًا', $mail->getHtmlBody());
        $this->assertStringContainsString('مستندات قاربت على الانتهاء', $mail->getTextBody());
        $this->assertSame('en', app()->getLocale());

        $this->assertStringContainsString('dir="ltr"', $this->mailWith($this->line())->getHtmlBody());
    }

    public function test_text_never_runs_as_markdown_or_html(): void
    {
        $mail = $this->mailWith(DigestMessage::make(InApp::text("[Pay here](https://bad.example) *now* <script>alert(1)</script>\n\n# Big\n\n<b>x</b>"))
            ->body(InApp::text("First\n\n[Second](https://bad.example)")));

        $html = $mail->getHtmlBody();

        $this->assertStringContainsString('[Pay here](https://bad.example) *now* &lt;script&gt;', $html);
        $this->assertStringContainsString('[Second](https://bad.example)', $html);
        $this->assertStringNotContainsString('href="https://bad.example"', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('First<br>', $html);

        // a subject is one line
        $this->assertStringNotContainsString("\n", $mail->getSubject());
    }

    public function test_a_link_cannot_run_script(): void
    {
        $html = $this->mailWith($this->line()->url('javascript:alert(1)'))->getHtmlBody();

        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_the_text_part_has_no_tags(): void
    {
        $text = $this->mailWith($this->line('Tom & "Jerry"'), $this->line('Two'))->getTextBody();

        $this->assertStringContainsString('Tom & "Jerry" expires soon', $text);
        $this->assertDoesNotMatchRegularExpression('/<\/?[a-z]+/i', $text);
    }

    public function test_long_digests_are_cut_with_a_count(): void
    {
        config(['delivra.digest.max_items' => 2]);

        $mail = $this->mailWith($this->line('One'), $this->line('Two'), $this->line('Three'), $this->line('Four'), $this->line('Five'));

        $this->assertSame('You have 5 updates', $mail->getSubject());
        $this->assertStringContainsString('Five expires', $mail->getHtmlBody());
        $this->assertStringNotContainsString('Three expires', $mail->getHtmlBody());
        $this->assertStringContainsString('3 more updates are not shown', $mail->getHtmlBody());
        $this->assertStringContainsString('3 more updates are not shown', $mail->getTextBody());
        $this->assertCount(0, $this->items());
    }

    public function test_the_inbox_button_is_off_until_set(): void
    {
        $this->assertStringNotContainsString('View all', $this->mailWith($this->line())->getHtmlBody());

        config(['delivra.digest.inbox_route' => 'inbox']);

        $mail = $this->mailWith($this->line());
        $this->assertStringContainsString('View all', $mail->getHtmlBody());
        $this->assertStringContainsString('http://localhost/inbox', $mail->getTextBody());
    }

    public function test_the_app_sets_the_mail_it_starts_from(): void
    {
        Digest::mailUsing(fn (DigestUser $user) => (new BrandedMailMessage)->from('brand@example.com', $user->name));

        $this->assertSame('brand@example.com', $this->mailWith($this->line())->getFrom()[0]->getAddress());
    }

    public function test_the_app_can_use_its_own_digest_class(): void
    {
        config(['delivra.digest.notification' => CustomDigest::class]);

        $this->assertSame('Custom: 1', $this->mailWith($this->line())->getSubject());
    }

    protected function mailWith(DigestMessage ...$lines): Email
    {
        return $this->mailFor([], ...$lines);
    }

    protected function mailFor(array $attributes, DigestMessage ...$lines): Email
    {
        $user = $this->user(attributes: $attributes);

        Carbon::setTestNow('2026-12-15 10:20:00');

        foreach ($lines as $line) {
            $user->notify(new LineNotification($line));
        }

        // after the weekly time too
        Carbon::setTestNow('2026-12-21 08:00:00');
        $this->sendDigests();

        return $this->mails()->last();
    }

    protected function assertOrder(string $content, array $parts): void
    {
        $position = 0;

        foreach ($parts as $part) {
            $found = strpos($content, $part, $position);

            $this->assertNotFalse($found, "[$part] is missing or in the wrong place.");
            $position = $found + strlen($part);
        }
    }
}

class BrandedMailMessage extends MailMessage {}

class CustomDigest extends DigestNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        return parent::toMail($notifiable)->subject('Custom: ' . $this->items->count());
    }
}
