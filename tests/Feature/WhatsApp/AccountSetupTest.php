<?php

namespace RSE\Delivra\Tests\Feature\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RSE\Delivra\Exceptions\WhatsApp\ApiErrorException;
use RSE\Delivra\Tests\TestCase;
use RSE\Delivra\WhatsApp\Account;

class AccountSetupTest extends TestCase
{
    protected const GRAPH = 'https://graph.facebook.com/v24.0/';

    /**
     * @return array<string, array{0: callable, 1: string, 2: string, 3: array}>
     */
    public static function calls(): array
    {
        return [
            'subscribe'   => [fn (Account $account) => $account->subscribe(), 'POST', 'waba-default/subscribed_apps', []],
            'unsubscribe' => [fn (Account $account) => $account->unsubscribe(), 'DELETE', 'waba-default/subscribed_apps', []],
            'register'    => [fn (Account $account) => $account->register('123456'), 'POST', '1001/register', ['messaging_product' => 'whatsapp', 'pin' => '123456']],
        ];
    }

    #[DataProvider('calls')]
    public function test_calls_meta_with_the_token_of_the_account(callable $call, string $method, string $path, array $body): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        $call(whatsapp()->account());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === $method
            && $request->url() === self::GRAPH . $path
            && $request->data() === $body
            && $request->hasHeader('Authorization', 'Bearer default-token'));
    }

    #[DataProvider('calls')]
    public function test_a_refused_call_throws_the_code_of_meta(callable $call, string $method, string $path, array $body): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'No', 'code' => 133005]], 400)]);

        try {
            $call(whatsapp()->account());
            $this->fail('No exception.');
        } catch (ApiErrorException $exception) {
            $this->assertSame(133005, $exception->getErrorCode());
        }
    }

    public function test_sends_once_without_retries_when_the_connection_drops(): void
    {
        config(['delivra.http.retry_delay' => 1]);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('down');
        });

        $attemptsOf = function (Account $account) use (&$attempts): int {
            $attempts = 0;
            rescue(fn () => $account->to('966500000000')->send(whatsapp()->text('Hi')), report: false);

            return $attempts;
        };

        $account = whatsapp()->account();

        $this->assertSame(1, $attemptsOf($account->withoutRetries()));
        $this->assertSame(1, $attemptsOf($account->withoutRetries()->from('support')));
        $this->assertSame(3, $attemptsOf($account));
    }

    public function test_waits_longer_for_a_registration_than_for_other_calls(): void
    {
        $seconds = [];
        Http::fake(function (Request $request, array $options) use (&$seconds) {
            $seconds[] = $options['timeout'];

            return Http::response(['success' => true]);
        });

        whatsapp()->account()->subscribe();
        whatsapp()->account()->withoutRetries()->register('123456');

        $this->assertSame([10, 60], $seconds);
    }

    public function test_creates_a_template_and_reads_the_list_again(): void
    {
        $template = ['name' => 'order_ready', 'language' => 'ar', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi']]];
        $list     = [];
        Http::fake(function (Request $request) use (&$list, $template) {
            if ($request->method() === 'POST') {
                $list = [['id' => '7', 'status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT'] + $template];

                return Http::response(['id' => '7', 'status' => 'PENDING', 'category' => 'UTILITY']);
            }

            return Http::response(['data' => $list]);
        });

        $templates = whatsapp()->account()->templates();
        $this->assertCount(0, $templates->all());

        $created = $templates->create($template);

        $this->assertSame(['order_ready', 'ar', 'PENDING', '7'], [$created->name, $created->language, $created->status, $created->id]);
        $this->assertSame('INVALID_FORMAT', $templates->all()->sole()->rejectedReason);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::GRAPH . 'waba-default/message_templates' && $request->data() === $template);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains(urldecode($request->url()), 'rejected_reason'));
    }

    public function test_a_refused_template_throws(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100]], 400)]);

        $this->expectException(ApiErrorException::class);

        whatsapp()->account()->templates()->create(['name' => 'x', 'language' => 'ar']);
    }
}
