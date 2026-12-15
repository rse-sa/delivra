<?php

namespace RSE\Delivra\Digest\Messages;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Traits\Conditionable;
use JsonSerializable;
use RSE\Delivra\Exceptions\Digest\InvalidMessageException;
use RSE\Delivra\InApp\Messages\Concerns\HasLink;
use RSE\Delivra\InApp\Messages\InAppMessage;
use RSE\Delivra\InApp\Values\RenderContext;
use RSE\Delivra\InApp\Values\Value;

/**
 * One line of a digest email. Text is stored as translation keys and rendered when the email is built.
 * It says what happened, never when to send it: timing lives in delivra.digest.categories.
 *
 * @implements Arrayable<string, mixed>
 */
class DigestMessage implements Arrayable, JsonSerializable
{
    use Conditionable;
    use HasLink;

    public const VERSION = 1;

    protected ?Value $title = null;

    protected ?Value $body = null;

    protected ?string $category = null;

    protected ?Model $subject = null;

    protected bool $replacing = false;

    protected array $data = [];

    public function __construct(string|Value|null $title = null, array $params = [])
    {
        if ($title !== null) {
            $this->title($title, $params);
        }
    }

    public static function make(string|Value|null $title = null, array $params = []): static
    {
        return new static($title, $params);
    }

    /**
     * The same news as a bell message: title, body, category, link, subject, replaces() and data.
     */
    public static function fromInApp(InAppMessage $message): static
    {
        $link = $message->toArray()['link'];

        $line = static::make($message->getTitle())
            ->body($message->getBody())
            ->category($message->getCategory())
            ->subject($message->getSubject())
            ->replaces($message->isReplacing())
            ->data($message->getData());

        return match (true) {
            isset($link['route']) => $line->route($link['route'], (array) $link['params']),
            isset($link['url'])   => $line->url($link['url']),
            default               => $line,
        };
    }

    /**
     * A translation key with its params, or a value such as InApp::text().
     */
    public function title(string|Value $title, array $params = []): static
    {
        $this->title = Value::from($title, $params);

        return $this;
    }

    public function body(string|Value|null $body, array $params = []): static
    {
        $this->body = $body === null ? null : Value::from($body, $params);

        return $this;
    }

    /**
     * Picks the timing and the heading in the email.
     */
    public function category(string|BackedEnum|null $category): static
    {
        $this->category = $category instanceof BackedEnum ? (string) $category->value : $category;

        return $this;
    }

    /**
     * The model the line is about. The line is dropped when the model is deleted before the email goes out.
     */
    public function subject(?Model $subject): static
    {
        $this->subject = $subject;

        return $this;
    }

    /**
     * Take the place of the waiting line with the same receiver, class, category and subject.
     */
    public function replaces(bool $replaces = true): static
    {
        $this->replacing = $replaces;

        return $this;
    }

    /**
     * Extra values for an app that overrides the email view. Repeated calls merge. JSON-safe values only.
     */
    public function data(array $data): static
    {
        $this->data = array_merge($this->data, $data);

        return $this;
    }

    public function getTitle(): ?Value
    {
        return $this->title;
    }

    public function getBody(): ?Value
    {
        return $this->body;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function getSubject(): ?Model
    {
        return $this->subject;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function isReplacing(): bool
    {
        return $this->replacing;
    }

    /**
     * Short text for logs and Delivra events: the title key, or the title rendered in the app locale.
     */
    public function description(): string
    {
        return (string) ($this->title?->toArray()['k']
            ?? $this->title?->render(new RenderContext(app()->getLocale(), (string) config('app.timezone'))));
    }

    /**
     * The JSON stored in the payload column.
     */
    public function toArray(): array
    {
        if ($this->title === null) {
            throw new InvalidMessageException('A digest line needs a title.');
        }

        if ($this->replacing && $this->subject === null) {
            throw new InvalidMessageException('A digest line needs a subject() to use replaces().');
        }

        return [
            'v'     => static::VERSION,
            'title' => $this->title->toArray(),
            'body'  => $this->body?->toArray(),
            'link'  => $this->linkToArray(),
            'data'  => (object) $this->data,
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
