<?php

namespace lameco\mcpactivity\tests\Support;

use Craft;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\oauth\Repositories;
use craft\oauth\Scope;
use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\CryptKey;
use markhuot\craftpest\factories\User as UserFactory;
use Psr\Http\Message\ServerRequestInterface;

class Mcp
{
    /**
     * Generates fresh signing keys in the test app's storage (git-ignored).
     *
     * The harness's storage path is relative, and Craft hands key paths to CryptKey as `file://` URLs, which only
     * resolve absolute paths; so the OAuth config points at the generated files by their absolute paths.
     */
    public static function generateKeys(): void
    {
        $oauth = Craft::$app->getOAuth();
        $oauth->generateKeys(true);
        $config = Craft::$app->getConfig()->getOAuth();
        $storage = (string)realpath(Craft::$app->getPath()->getStoragePath());
        $config->privateKey = "$storage/oauth-private.key";
        $config->publicKey = "$storage/oauth-public.key";
    }

    /** An admin who may use every MCP scope. */
    public static function admin(): User
    {
        return UserFactory::factory()->admin(true)->set('active', true)->create();
    }

    public static function requestWithBearer(string $token): ServerRequestInterface
    {
        return new ServerRequest('POST', 'https://example.test/mcp', ['Authorization' => "Bearer $token"]);
    }

    /**
     * Registers a client the way dynamic client registration stores one.
     */
    public static function registerClient(string $name): string
    {
        $id = StringHelper::UUID();
        Db::insert(Table::OAUTH_CLIENTS, [
            'id' => $id,
            'name' => $name,
            'redirect_uris' => '["http://localhost/callback"]',
            'grant_types' => '["authorization_code","refresh_token"]',
            'revoked' => false,
            'created_at' => Db::prepareDateForDb(new DateTime()),
        ]);

        return $id;
    }

    /**
     * Issues and stores an MCP access token for a client, as the authorization code grant would.
     *
     * @param string[] $scopes
     */
    public static function issueToken(string $clientId, User $user, DateTimeImmutable $expiresAt, array $scopes = ['mcp:read']): string
    {
        $oauth = Craft::$app->getOAuth();
        $repository = new Repositories($oauth->getResource('mcp'));
        $client = $repository->getClientEntity($clientId) ?? throw new \RuntimeException("Unknown client $clientId");
        $token = $repository->getNewToken($client, array_map(function(string $id) {
            $scope = new Scope();
            $scope->setIdentifier($id);
            return $scope;
        }, $scopes), (string)$user->id);
        $token->setIdentifier(bin2hex(random_bytes(40)));
        $token->setExpiryDateTime($expiresAt);
        // Craft keeps its key loader private; generateKeys() above points the config at the key file.
        $token->setPrivateKey(new CryptKey((string)Craft::$app->getConfig()->getOAuth()->privateKey));
        $repository->persistNewAccessToken($token);

        return $token->toString();
    }
}
