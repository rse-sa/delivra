<?php

namespace RSE\Delivra\Digest\Notifications;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use RSE\Delivra\Digest\DigestManager;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\InApp\InAppManager;
use Symfony\Component\Mime\Email;

/**
 * The digest email. Extend it and set your class in delivra.digest.notification to change it,
 * or to add another channel with its own to...() method.
 */
class DigestNotification extends Notification
{
    /**
     * @param  Collection<int, DigestItem>  $items  newest first
     */
    public function __construct(public Collection $items) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $lines   = $this->lines($notifiable);
        $inbox   = $this->inboxUrl($notifiable);
        $heading = trans_choice('delivra::digest.heading', $this->items->count());

        $data = [
            'heading'   => $heading,
            'sections'  => $this->sections($lines),
            'hidden'    => $this->items->count() - $lines->count(),
            'inbox_url' => $inbox,
            'color'     => config('delivra.digest.color') ?: '#1D4ED8',
            'rtl'      => in_array(Str::before(str_replace('-', '_', app()->getLocale()), '_'), ['ar', 'fa', 'he', 'ur'], true),
        ];

        return DigestManager::newMailMessage($notifiable)
            ->subject($this->items->count() === 1 ? Str::squish((string) $lines->first()['title']) : $heading)
            ->greeting($heading)
            ->line($this->html($data))
            ->when($inbox, fn (MailMessage $message) => $message->action(__('delivra::digest.view_all'), $inbox))
            // the template's own text part would show the tags of the list
            ->withSymfonyMessage(fn (Email $email) => $email->text(html_entity_decode(view('delivra::digest.text', $data)->render(), ENT_QUOTES)));
    }

    /**
     * The rendered lines that fit in the email.
     *
     * @return Collection<int, array>
     */
    protected function lines(object $notifiable): Collection
    {
        $timezone = InAppManager::resolveTimezone($notifiable instanceof Model ? $notifiable : null);

        return $this->items
            ->take((int) config('delivra.digest.max_items', 50))
            ->map(fn (DigestItem $item) => $item->render(null, $timezone))
            ->map(fn (array $line) => ['url' => $this->safeUrl($line['url']), 'when' => $this->when($line['created_at'])] + $line)
            ->values();
    }

    /**
     * Short enough for the side of a line: the time today, then yesterday, the weekday, the date.
     */
    protected function when(Carbon $time): string
    {
        $days = (int) $time->copy()->startOfDay()->diffInDays(now($time->getTimezone())->startOfDay(), true);

        return match (true) {
            $days === 0 => $time->translatedFormat('g:i a'),
            $days === 1 => __('delivra::digest.yesterday'),
            $days < 7   => $time->translatedFormat('l'),
            default     => $time->translatedFormat('j F'),
        };
    }

    /**
     * Labelled categories in config order, then everything else under "Other".
     *
     * @return list<array{label: ?string, lines: list<array>}>
     */
    protected function sections(Collection $lines): array
    {
        $labels = collect(config('delivra.digest.categories', []))->map(fn (array $category) => $category['label'] ?? null)->filter();

        [$labelled, $others] = $lines->partition(fn (array $line) => $labels->has($line['category'] ?? ''));

        $sections = $labels
            ->map(fn (string $label, string $category) => [
                'label' => __($label),
                'lines' => $labelled->where('category', $category)->values()->all(),
            ])
            ->filter(fn (array $section) => $section['lines'] !== [])
            ->values();

        if ($others->isNotEmpty()) {
            $sections->push([
                'label' => $sections->isEmpty() ? null : __('delivra::digest.other'),
                'lines' => $others->values()->all(),
            ]);
        }

        return $sections->all();
    }

    protected function inboxUrl(object $notifiable): ?string
    {
        $route = config('delivra.digest.inbox_route');

        return $route ? route($route) : null;
    }

    /**
     * One HTML block without line breaks: a blank line would hand the rest to the Markdown parser.
     */
    protected function html(array $data): HtmlString
    {
        return new HtmlString(trim(preg_replace('/[ \t]*[\r\n]+[ \t]*/', ' ', view('delivra::digest.list', $data)->render())));
    }

    /**
     * Mail clients need full web links, and nothing that runs.
     */
    protected function safeUrl(?string $url): ?string
    {
        return match (true) {
            $url === null                                                                  => null,
            Str::startsWith(strtolower($url), ['http://', 'https://', 'mailto:', 'tel:'])  => $url,
            Str::startsWith($url, '/')                                                     => url($url),
            default                                                                        => null,
        };
    }
}
