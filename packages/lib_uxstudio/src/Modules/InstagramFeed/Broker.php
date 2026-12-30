<?php

namespace Ux1\UxStudio\Modules\InstagramFeed;

use Ux1\UxStudio\Core\ApiException;
use Ux1\UxStudio\Core\ModuleContext;

\defined('_JEXEC') or die;

/**
 * Signed calls to the sign-in brokers of UX1 Network app (`instagram_broker`, `social_broker`) through the CA connector's
 * client. The brokers keep the app secrets; the site gets the tokens once, by a one-time ticket.
 */
final class Broker
{
    private const CLIENT = '\\Ux1\\UxStudio\\Modules\\CaConnector\\CaClient';

    public function __construct(private ModuleContext $ctx)
    {
    }

    /**
     * @param string              $page   instagram_broker | social_broker
     * @param string              $action start | claim | refresh
     * @param array<string,mixed> $body
     * @return array<string,mixed> the decoded answer
     * @throws ApiException
     */
    public function call(string $page, string $action, array $body): array
    {
        $class  = self::CLIENT;
        $client = CaSource::availability($this->ctx) === 'ok' ? $class::fromContext($this->ctx) : null;
        if ($client === null) {
            throw new ApiException($this->ctx->t('UXS_INSTAGRAM_FEED_ERR_NOT_PAIRED'), 424, 'not_paired');
        }
        try {
            $answer = $client->post($page, ['action' => $action], $body);
        } catch (\Throwable $e) {
            throw new ApiException(mb_substr(strip_tags($e->getMessage()), 0, 250), 502, 'broker');
        }
        if (empty($answer['success'])) {
            $msg = mb_substr(strip_tags((string) ($answer['error'] ?? '')), 0, 250);
            throw new ApiException($this->ctx->t('UXS_INSTAGRAM_FEED_ERR_CA', $msg !== '' ? $msg : '?'), 502, 'broker');
        }

        return $answer;
    }

    /** The address the broker sends the browser to must be a web address (plain http only for a development machine). */
    public static function safeAuthUrl(mixed $url): string
    {
        $url = \is_string($url) ? $url : '';

        return preg_match('#^(https://[^\s"<>\\\\]+|http://(localhost|127\.0\.0\.1)(:\d+)?/[^\s"<>\\\\]*)$#i', $url) ? $url : '';
    }
}
