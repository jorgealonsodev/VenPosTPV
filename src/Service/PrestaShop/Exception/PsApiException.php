<?php

declare(strict_types=1);

namespace VenPosTPV\Service\PrestaShop\Exception;

use RuntimeException;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

final class PsApiException extends RuntimeException
{
    private ?ResponseInterface $response = null;

    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        ?ResponseInterface $response = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->response = $response;
    }

    public function getResponse(): ?ResponseInterface
    {
        return $this->response;
    }

    /** The longest summary of an error body kept in the message. */
    private const SUMMARY_MAX_LENGTH = 300;

    /**
     * $message may be the raw body of the shop's answer: it is reduced to one
     * readable line (see summarize()), so a log or a cron alert shows what happened.
     */
    public static function httpError(int $code, string $message, ?ResponseInterface $response = null): self
    {
        return new self(
            sprintf('PrestaShop API HTTP error %d: %s', $code, self::summarize($message)),
            $code,
            null,
            $response
        );
    }

    /**
     * One line for an error body: an HTML page becomes `HTML page "<its title>"`
     * (or just `HTML page` without a title); any other text has its whitespace runs,
     * line breaks included, collapsed to single spaces. Capped at SUMMARY_MAX_LENGTH characters.
     */
    private static function summarize(string $body): string
    {
        if (preg_match('/<!doctype\s+html|<html[\s>]/i', $body) === 1) {
            $title = preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $match) === 1
                ? self::collapse(html_entity_decode(strip_tags($match[1]), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'))
                : '';
            $summary = $title !== '' ? sprintf('HTML page "%s"', $title) : 'HTML page';
        } else {
            $summary = self::collapse($body);
        }

        return mb_substr($summary, 0, self::SUMMARY_MAX_LENGTH);
    }

    private static function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    public static function networkError(string $message, Throwable $previous): self
    {
        return new self(
            sprintf('PrestaShop API network error: %s', $message),
            0,
            $previous
        );
    }

    public static function rateLimitExceeded(int $retryAfter): self
    {
        return new self(
            sprintf('PrestaShop API rate limit exceeded. Retry after %d seconds.', $retryAfter),
            429
        );
    }
}
