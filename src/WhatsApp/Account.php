<?php

namespace RSE\Delivra\WhatsApp;

use finfo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RSE\Delivra\Exceptions\WhatsApp\ApiErrorException;
use RSE\Delivra\Exceptions\WhatsApp\WhatsAppException;
use RSE\Delivra\WhatsApp\Messages\Message;
use RSE\Delivra\WhatsApp\Templates\Template;
use RSE\Delivra\WhatsApp\Templates\TemplateRegistry;
use SplFileInfo;

/**
 * One WhatsApp Business Account with its phone numbers.
 */
class Account
{
    /** Meta can need more than 10 seconds to register a number, and it registers it also when nobody waits. */
    protected const REGISTER_TIMEOUT = 60;

    protected ?TemplateRegistry $templates = null;

    /**
     * @param  string|null  $number  number name from config or a raw phone_number_id
     */
    public function __construct(
        protected WhatsAppManager $manager,
        public readonly string $name,
        protected array $config,
        protected ?string $number = null,
    ) {}

    /**
     * Same account, sending from another number.
     */
    public function from(string $number): static
    {
        return new static($this->manager, $this->name, $this->config, $number);
    }

    /**
     * Same account, but a request that lost its connection is not repeated: Meta may have done the work already.
     */
    public function withoutRetries(): static
    {
        return new static($this->manager, $this->name, ['retries' => 1] + $this->config, $this->number);
    }

    public function hasExplicitNumber(): bool
    {
        return $this->number !== null;
    }

    public function phoneNumberId(): string
    {
        $numbers = $this->numbers();
        $number  = $this->number ?? $this->config['default_number'] ?? array_key_first($numbers);

        $id = $numbers[$number] ?? (in_array($number, $numbers, true) ? $number : null);

        if (! $id) {
            throw new WhatsAppException("WhatsApp number [{$number}] is not configured for account [{$this->name}].");
        }

        return $id;
    }

    /** @return array<string, string> name => phone_number_id */
    public function numbers(): array
    {
        return array_filter($this->config['numbers'] ?? []);
    }

    public function ownsPhoneNumberId(string $phoneNumberId): bool
    {
        return in_array($phoneNumberId, $this->numbers(), true);
    }

    public function businessAccountId(): ?string
    {
        return $this->config['business_account_id'] ?? null;
    }

    public function appSecret(): ?string
    {
        return $this->config['app_secret'] ?? null;
    }

    public function http(): PendingRequest
    {
        $token = $this->config['token'] ?? null;

        if (! $token) {
            throw new WhatsAppException("WhatsApp token is missing for account [{$this->name}].");
        }

        $baseUrl = rtrim($this->manager->getConfig('graph_url', 'https://graph.facebook.com'), '/')
            . '/' . $this->manager->getConfig('graph_version', 'v24.0');

        // retry only on network errors, a 4xx retry would send the message twice
        return Http::baseUrl($baseUrl)
            ->withToken($token)
            ->acceptJson()
            ->timeout(config('delivra.http.timeout', 10))
            ->connectTimeout(config('delivra.http.connect_timeout', 5))
            ->retry(
                $this->config['retries'] ?? config('delivra.http.retries', 3),
                config('delivra.http.retry_delay', 100),
                fn ($exception) => $exception instanceof ConnectionException,
                throw: false,
            );
    }

    public function to(string|array $recipients): PendingWhatsApp
    {
        return new PendingWhatsApp($this->manager, $this, (array) $recipients);
    }

    public function send(Message|Template $message): WhatsAppResponse|WhatsAppBatchResponse|null
    {
        return (new PendingWhatsApp($this->manager, $this))->send($message);
    }

    /**
     * Let the app of the token receive the webhooks of this business account.
     */
    public function subscribe(): void
    {
        $this->request('post', $this->requireBusinessAccountId() . '/subscribed_apps');
    }

    /**
     * Stop the webhooks for the app of the token. Other apps of the account stay subscribed.
     */
    public function unsubscribe(): void
    {
        $this->request('delete', $this->requireBusinessAccountId() . '/subscribed_apps');
    }

    /**
     * Register the number for the Cloud API. The PIN is its two-step verification: a new one is set, an existing one
     * must match. Meta allows 10 tries in 72 hours.
     */
    public function register(string $pin): void
    {
        $this->request('post', $this->phoneNumberId() . '/register', ['messaging_product' => 'whatsapp', 'pin' => $pin], static::REGISTER_TIMEOUT);
    }

    public function requireBusinessAccountId(): string
    {
        return $this->businessAccountId() ?: throw new WhatsAppException("WhatsApp business_account_id is missing for account [{$this->name}].");
    }

    /**
     * @throws ApiErrorException
     */
    protected function request(string $method, string $path, array $data = [], ?int $timeout = null): Response
    {
        $http     = $this->http();
        $response = ($timeout ? $http->timeout($timeout) : $http)->{$method}($path, $data);

        if ($response->failed()) {
            throw ApiErrorException::fromResponse($response);
        }

        return $response;
    }

    /**
     * Mark an inbound message as read, optionally showing the typing indicator.
     */
    public function markAsRead(string $messageId, bool $typing = false): bool
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'status'            => 'read',
            'message_id'        => $messageId,
        ];

        if ($typing) {
            $payload['typing_indicator'] = ['type' => 'text'];
        }

        $response = $this->http()->post($this->phoneNumberId() . '/messages', $payload);

        if ($response->failed()) {
            throw ApiErrorException::fromResponse($response);
        }

        return (bool) $response->json('success');
    }

    /**
     * Upload a local file to Meta and return its media id. Meta keeps it for 30 days.
     */
    public function upload(string|SplFileInfo $file, ?string $filename = null): string
    {
        $path = $file instanceof SplFileInfo ? $file->getPathname() : $file;

        if (! is_file($path)) {
            throw new WhatsAppException("WhatsApp media file [{$path}] does not exist.");
        }

        $filename ??= $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($path);

        return $this->uploadContents(file_get_contents($path), $filename, File::mimeType($path) ?: null);
    }

    /**
     * Upload raw bytes, e.g. from a Storage disk, and return the media id.
     */
    public function uploadContents(string $contents, string $filename, ?string $mimeType = null): string
    {
        $mimeType ??= (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream';

        return $this->manager->uploadMedia($this, $contents, $filename, $mimeType);
    }

    public function mediaUrl(string $mediaId): string
    {
        $response = $this->http()->get($mediaId);

        if ($response->failed()) {
            throw ApiErrorException::fromResponse($response);
        }

        return $response->json('url');
    }

    public function downloadMedia(string $mediaId): Media
    {
        $url      = $this->mediaUrl($mediaId);
        $response = $this->http()->withHeaders(['Accept' => '*/*'])->get($url);

        if ($response->failed()) {
            throw ApiErrorException::fromResponse($response);
        }

        return new Media($mediaId, $response->header('Content-Type') ?: 'application/octet-stream', $response->body());
    }

    public function templates(): TemplateRegistry
    {
        return $this->templates ??= new TemplateRegistry($this, (int) $this->manager->getConfig('templates_cache_ttl', 3600));
    }

    public function manager(): WhatsAppManager
    {
        return $this->manager;
    }
}
