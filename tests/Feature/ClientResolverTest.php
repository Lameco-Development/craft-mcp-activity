<?php

use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use GuzzleHttp\Psr7\ServerRequest;
use lameco\mcpactivity\log\ClientResolver;
use lameco\mcpactivity\tests\Support\Mcp;

beforeEach(function() {
    Mcp::generateKeys();
});

it('labels a personal access token with its own name', function() {
    $token = Craft::$app->getOAuth()->createPersonalAccessToken(Mcp::admin(), 'Reporting script', ['mcp:read'], new DateInterval('PT1H'));

    $client = (new ClientResolver())->resolve(Mcp::requestWithBearer($token));

    $clientId = (new Query())->select(['client_id'])->from(Table::OAUTH_ACCESS_TOKENS)->where(['name' => 'Reporting script'])->scalar();
    expect($client)->toBe(['clientId' => $clientId, 'label' => 'Reporting script']);
});

it('labels a personal access token with an empty name as stored', function() {
    $token = Craft::$app->getOAuth()->createPersonalAccessToken(Mcp::admin(), '', ['mcp:read'], new DateInterval('PT1H'));
    $clientId = (new Query())->select(['client_id'])->from(Table::OAUTH_ACCESS_TOKENS)->where(['name' => ''])->scalar();

    expect((new ClientResolver())->resolve(Mcp::requestWithBearer($token)))
        ->toBe(['clientId' => $clientId, 'label' => '']);
});

it('labels a personal access token without a stored name with its client name', function() {
    $token = Craft::$app->getOAuth()->createPersonalAccessToken(Mcp::admin(), 'Reporting script', ['mcp:read'], new DateInterval('PT1H'));
    $clientId = (new Query())->select(['client_id'])->from(Table::OAUTH_ACCESS_TOKENS)->where(['name' => 'Reporting script'])->scalar();
    Db::update(Table::OAUTH_ACCESS_TOKENS, ['name' => null], ['name' => 'Reporting script']);
    $clientName = (new Query())->select(['name'])->from(Table::OAUTH_CLIENTS)->where(['id' => $clientId])->scalar();

    expect((new ClientResolver())->resolve(Mcp::requestWithBearer($token)))
        ->toBe(['clientId' => $clientId, 'label' => $clientName]);
});

it('labels a registered client with its client name', function() {
    $clientId = Mcp::registerClient('Claude');
    $token = Mcp::issueToken($clientId, Mcp::admin(), new DateTimeImmutable('+1 hour'));

    expect((new ClientResolver())->resolve(Mcp::requestWithBearer($token)))
        ->toBe(['clientId' => $clientId, 'label' => 'Claude']);
});

it('returns null for a revoked token', function() {
    $token = Craft::$app->getOAuth()->createPersonalAccessToken(Mcp::admin(), 'Reporting script', ['mcp:read'], new DateInterval('PT1H'));
    Db::update(Table::OAUTH_ACCESS_TOKENS, ['revoked' => true], ['name' => 'Reporting script']);

    expect((new ClientResolver())->resolve(Mcp::requestWithBearer($token)))->toBeNull();
});

it('returns null for an expired token', function() {
    $token = Mcp::issueToken(Mcp::registerClient('Claude'), Mcp::admin(), new DateTimeImmutable('-1 minute'));

    expect((new ClientResolver())->resolve(Mcp::requestWithBearer($token)))->toBeNull();
});

it('returns null without an Authorization header', function() {
    expect((new ClientResolver())->resolve(new ServerRequest('POST', 'https://example.test/mcp')))->toBeNull();
});

it('returns null without an Authorization header when the OAuth keys are unavailable', function() {
    $config = Craft::$app->getConfig()->getOAuth();
    $publicKey = $config->publicKey;
    $config->publicKey = Craft::$app->getPath()->getStoragePath() . '/missing-oauth-public.key';

    try {
        expect((new ClientResolver())->resolve(new ServerRequest('POST', 'https://example.test/mcp')))->toBeNull();
    } finally {
        $config->publicKey = $publicKey;
    }
});
