<?php

namespace CashierCore\Gateway\Data;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

/**
 * What the customer must do to complete an on-session payment.
 */
final readonly class PendingAction implements Responsable
{
    /** A full HTML page, e.g. the bank's auto-submitting 3DS form. */
    public const HTML = 'html';

    /** A URL to redirect to, e.g. a hosted payment page. */
    public const REDIRECT = 'redirect';

    /** A script snippet to embed in a page, e.g. the iyzico checkout form. */
    public const EMBED = 'embed';

    public function __construct(
        public string $kind,
        public string $content,
        /** Gateway reference used to match the callback (checkout token, conversation id...). */
        public string $gatewayReference,
        public ?CarbonImmutable $expiresAt = null,
        public array $raw = [],
        /**
         * Driver-private data the engine stores with the payment and hands back in
         * PendingPaymentContext::$state (e.g. the flow used, a card stored before 3DS).
         * Must be JSON-serialisable.
         */
        public array $state = [],
    ) {
    }

    public static function html(string $html, string $reference, array $raw = [], array $state = []): self
    {
        return new self(self::HTML, $html, $reference, raw: $raw, state: $state);
    }

    public static function redirect(string $url, string $reference, ?CarbonImmutable $expiresAt = null, array $raw = [], array $state = []): self
    {
        return new self(self::REDIRECT, $url, $reference, $expiresAt, $raw, $state);
    }

    public static function embed(string $snippet, string $reference, ?CarbonImmutable $expiresAt = null, array $raw = [], array $state = []): self
    {
        return new self(self::EMBED, $snippet, $reference, $expiresAt, $raw, $state);
    }

    public function toResponse($request)
    {
        return match ($this->kind) {
            self::REDIRECT => new RedirectResponse($this->content, 303),
            self::EMBED => new Response(View::make('cashier::embed', ['content' => $this->content])->render()),
            default => new Response($this->content, 200, ['Content-Type' => 'text/html; charset=UTF-8']),
        };
    }
}
