<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Exceptions\Digest\InvalidMessageException;
use RSE\Delivra\Facades\InApp;
use RSE\Delivra\InApp\Messages\InAppMessage;

class DigestMessageTest extends DigestTestCase
{
    public function test_it_builds_the_versioned_payload(): void
    {
        $document = $this->document();

        $payload = $this->payload(DigestMessage::make('notifications.expiring', ['document' => 'Lease'])
            ->body('notifications.expiring_body', ['date' => InApp::date('2026-12-20')])
            ->route('documents.show', ['document' => $document])
            ->data(['amount' => 5])
            ->data(['currency' => 'SAR']));

        $this->assertSame([
            'v'     => 1,
            'title' => ['t' => 'trans', 'k' => 'notifications.expiring', 'p' => ['document' => 'Lease']],
            'body'  => ['t' => 'trans', 'k' => 'notifications.expiring_body', 'p' => ['date' => ['t' => 'date', 'v' => '2026-12-20']]],
            'link'  => ['route' => 'documents.show', 'params' => ['document' => $document->id]],
            'data'  => ['amount' => 5, 'currency' => 'SAR'],
        ], $payload);
    }

    public function test_a_title_is_required(): void
    {
        $this->expectException(InvalidMessageException::class);

        DigestMessage::make()->toArray();
    }

    public function test_replaces_needs_a_subject(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->line()->replaces()->toArray();
    }

    public function test_the_replace_flag_stays_out_of_the_payload(): void
    {
        $line = $this->line()->subject($this->document());

        $this->assertSame($this->payload($line), $this->payload((clone $line)->replaces()));
    }

    public function test_it_copies_a_bell_message(): void
    {
        $document = $this->document();

        $line = DigestMessage::fromInApp(InAppMessage::make('notifications.expiring', ['document' => 'Lease'])
            ->body('notifications.expiring_body', ['date' => InApp::date('2026-12-20')])
            ->category('documents')
            ->subject($document)
            ->route('documents.show', ['document' => $document])
            ->data(['amount' => 5]));

        $this->assertSame('documents', $line->getCategory());
        $this->assertTrue($line->getSubject()->is($document));
        $this->assertSame(['route' => 'documents.show', 'params' => ['document' => $document->id]], $this->payload($line)['link']);
        $this->assertSame(['amount' => 5], $this->payload($line)['data']);
        $this->assertSame('notifications.expiring_body', $this->payload($line)['body']['k']);

        $this->assertFalse($line->isReplacing());
        $this->assertTrue(DigestMessage::fromInApp(InAppMessage::make('x')->subject($document)->replaces())->isReplacing());

        $this->assertSame(['url' => 'https://a.test'], $this->payload(DigestMessage::fromInApp(InAppMessage::make('x')->url('https://a.test')))['link']);
        $this->assertNull($this->payload(DigestMessage::fromInApp(InAppMessage::make('x')))['link']);
    }

    protected function payload(DigestMessage $message): array
    {
        return json_decode(json_encode($message), true);
    }
}
