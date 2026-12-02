<?php

namespace lameco\mcpactivity\log;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\oauth\Client;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Names the app behind an MCP request from its bearer token.
 */
class ClientResolver
{
    /**
     * @return array{clientId: string, label: string}|null `null` when the request carries no valid MCP token.
     */
    public function resolve(ServerRequestInterface $request): ?array
    {
        // Craft loads the OAuth keys before League looks for a token, so a request without one would fail on missing
        // keys instead of simply carrying no client; checked the way OAuth::authenticate() does.
        if (!preg_match('/^\s*Bearer\s+\S/i', $request->getHeader('authorization')[0] ?? '')) {
            return null;
        }

        try {
            $request = Craft::$app->getOAuth()->resourceServer('mcp')->validateAuthenticatedRequest($request);
        } catch (OAuthServerException) {
            return null;
        }

        $clientId = (string)$request->getAttribute('oauth_client_id');
        $client = (new Query())->from(Table::OAUTH_CLIENTS)->where(['id' => $clientId])->one();
        if (!$client) {
            return ['clientId' => $clientId, 'label' => $clientId];
        }

        // Every personal access token shares one client, so only the token's own name tells them apart.
        if ((new Client($client))->supportsGrantType('personal_access')) {
            $name = (new Query())
                ->select(['name'])
                ->from(Table::OAUTH_ACCESS_TOKENS)
                ->where(['id' => (string)$request->getAttribute('oauth_access_token_id')])
                ->scalar();
            if (is_string($name)) {
                return ['clientId' => $clientId, 'label' => $name];
            }
        }

        return ['clientId' => $clientId, 'label' => (string)$client['name']];
    }
}
