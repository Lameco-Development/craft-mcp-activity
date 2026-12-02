<?php

use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\web\CpScreenResponseBehavior;
use craft\web\TemplateResponseBehavior;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\tests\Support\Mcp;
use markhuot\craftpest\factories\User as UserFactory;
use markhuot\craftpest\test\TestCase;
use markhuot\craftpest\web\TestableResponse;
use Pest\Support\HigherOrderTapProxy;

// craft-pest reuses the response object between requests, and Controller::asCpScreen() returns early
// without setting the format when the behavior from an earlier screen is still attached.
beforeEach(function() {
    Craft::$app->getResponse()->detachBehavior(CpScreenResponseBehavior::NAME);
    Craft::$app->getResponse()->detachBehavior(TemplateResponseBehavior::NAME);
});

/**
 * The running test case, typed for static analysis: Pest binds `$this` in test closures dynamically.
 */
function activityScreensCase(): TestCase
{
    $proxy = test();
    assert($proxy instanceof HigherOrderTapProxy && $proxy->target instanceof TestCase);

    return $proxy->target;
}

/**
 * Stores a logged call the way the activity filter writes one.
 *
 * @param array<string, mixed> $overrides
 */
function activityScreensCall(array $overrides = []): int
{
    $row = [
        'requestUid' => StringHelper::UUID(),
        'userId' => null,
        'userLabel' => 'editor',
        'oauthClientId' => 'client-1',
        'clientLabel' => 'Claude',
        'clientInfoName' => 'claude-ai',
        'clientInfoVersion' => '1.0',
        'sessionId' => 'session-1',
        'method' => 'tools/call',
        'capability' => 'entries.save',
        'outcome' => 'success',
        'errorMessage' => null,
        'arguments' => ['entryId' => 12, 'title' => ['length' => 5]],
        'argumentsHash' => str_repeat('a', 64),
        'elements' => [],
        'durationMs' => 42,
        ...$overrides,
    ];
    (new CallRepository())->save($row);

    return (int)(new CallRepository())->query()->select('id')->where(['requestUid' => $row['requestUid']])->scalar();
}

function activityScreensAt(string $date): string
{
    return Db::prepareDateForDb(new DateTime($date, new DateTimeZone(Craft::$app->getTimeZone())));
}

/**
 * @param array<string, scalar> $params
 */
function activityScreensTableData(array $params = []): TestableResponse
{
    $query = $params ? '?' . http_build_query($params) : '';

    return activityScreensCase()->http('get', "/admin/actions/mcp-activity/activity/table-data$query")
        ->addHeader('Accept', 'application/json')
        ->send();
}

/**
 * @return list<int>
 */
function activityScreensIds(TestableResponse $response): array
{
    return array_map(fn(array $row) => (int)$row['id'], $response->json()->json('data'));
}

function activityScreensEntry(): Entry
{
    $entries = Craft::$app->getEntries();
    $type = new EntryType(['name' => 'AS page', 'handle' => 'asPage']);
    expect($entries->saveEntryType($type))->toBeTrue();
    $section = new Section([
        'name' => 'AS pages',
        'handle' => 'asPages',
        'type' => Section::TYPE_CHANNEL,
        'enableVersioning' => true,
    ]);
    $section->setSiteSettings([new Section_SiteSettings([
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'enabledByDefault' => true,
        'hasUrls' => false,
    ])]);
    $section->setEntryTypes([$type]);
    expect($entries->saveSection($section))->toBeTrue();

    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'title' => 'Opening hours']);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    return $entry;
}

it('refuses users without the Access MCP Activity permission', function() {
    $case = activityScreensCase();
    $id = activityScreensCall();
    $user = UserFactory::factory()->set('active', true)->create();
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp']);
    $case->actingAs($user)->withExceptionHandling();

    $case->get('/admin/mcp-activity')->assertForbidden();
    activityScreensTableData()->assertForbidden();
    $case->get("/admin/mcp-activity/$id")->assertForbidden();
});

it('lets users with only the Access MCP Activity permission see the list and a call', function() {
    $case = activityScreensCase();
    $id = activityScreensCall();
    $user = UserFactory::factory()->set('active', true)->create();
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'accessPlugin-mcp-activity']);
    $case->actingAs($user);

    $case->get('/admin/mcp-activity')->assertOk();
    $case->get("/admin/mcp-activity/$id")->assertOk();
    expect(activityScreensIds(activityScreensTableData()))->toHaveCount(1);
});

it('pages table data newest first', function() {
    $case = activityScreensCase();
    $ids = [];
    for ($i = 0; $i < 60; $i++) {
        $ids[] = activityScreensCall(['dateCreated' => activityScreensAt("2026-11-01 00:00 +$i minutes")]);
    }
    $newestFirst = array_reverse($ids);
    $case->actingAs(Mcp::admin());

    // Read each response before the next request: craft-pest reuses response state between requests.
    $first = activityScreensTableData(['page' => 1, 'per_page' => 50]);
    $first->assertOk();
    $firstPagination = $first->json()->json('pagination');
    $firstIds = activityScreensIds($first);
    $secondIds = activityScreensIds(activityScreensTableData(['page' => 2, 'per_page' => 50]));

    expect($firstPagination)->toMatchArray([
        'total' => 60,
        'per_page' => 50,
        'current_page' => 1,
        'last_page' => 2,
    ])
        ->and($firstIds)->toBe(array_slice($newestFirst, 0, 50))
        ->and($secondIds)->toBe(array_slice($newestFirst, 50));
});

it('filters table data by user, app, tool, outcome, date range and element', function() {
    $case = activityScreensCase();
    $editor = UserFactory::factory()->set('active', true)->create();
    $other = activityScreensCall(['userId' => null, 'userLabel' => 'someone', 'clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $byUser = activityScreensCall(['userId' => $editor->id, 'userLabel' => $editor->username, 'clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $byApp = activityScreensCall(['clientLabel' => 'Claude', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $byTool = activityScreensCall(['clientLabel' => 'Cursor', 'capability' => 'entries.save', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $byOutcome = activityScreensCall(['clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'protocolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $inRange = activityScreensCall(['clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-11-15 23:30')]);
    $afterRange = activityScreensCall(['clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-11-16 00:30')]);
    $byElement = activityScreensCall(['clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00'), 'elements' => [
        ['elementId' => 77, 'canonicalId' => 77, 'draftId' => null, 'ownerId' => null, 'siteId' => 1, 'type' => Entry::class, 'action' => 'saved', 'revisionId' => 78],
    ]]);
    $byDraftOfElement = activityScreensCall(['clientLabel' => 'Cursor', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00'), 'elements' => [
        ['elementId' => 90, 'canonicalId' => 77, 'draftId' => 5, 'ownerId' => null, 'siteId' => 1, 'type' => Entry::class, 'action' => 'saved', 'revisionId' => null],
    ]]);
    $searchable = activityScreensCall(['clientLabel' => 'Windsurf', 'capability' => 'entries.get', 'outcome' => 'toolError', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $case->actingAs(Mcp::admin());

    expect(activityScreensIds(activityScreensTableData(['userId' => $editor->id])))->toBe([$byUser])
        ->and(activityScreensIds(activityScreensTableData(['client' => 'Claude'])))->toBe([$byApp])
        ->and(activityScreensIds(activityScreensTableData(['capability' => 'entries.save'])))->toBe([$byTool])
        ->and(activityScreensIds(activityScreensTableData(['outcome' => 'protocolError'])))->toBe([$byOutcome])
        ->and(activityScreensIds(activityScreensTableData(['from' => '2026-11-15', 'to' => '2026-11-15'])))->toBe([$inRange])
        ->and(activityScreensIds(activityScreensTableData(['from' => '2026-11-16'])))->toBe([$afterRange])
        ->and(activityScreensIds(activityScreensTableData(['to' => '2026-09-30'])))->toBe([])
        ->and(activityScreensIds(activityScreensTableData(['elementId' => 77])))->toEqualCanonicalizing([$byElement, $byDraftOfElement])
        ->and(activityScreensIds(activityScreensTableData(['search' => 'windsurf'])))->toBe([$searchable])
        ->and(activityScreensIds(activityScreensTableData(['search' => 'someone'])))->toBe([$other])
        ->and(activityScreensIds(activityScreensTableData(['client' => 'Cursor', 'outcome' => 'toolError', 'to' => '2026-10-01', 'search' => 'entries.get'])))
        ->toEqualCanonicalizing([$other, $byUser, $byElement, $byDraftOfElement]);
});

it('shows a call with its argument summary and element links', function() {
    $case = activityScreensCase();
    $entry = activityScreensEntry();
    $entry->title = 'Opening hours (changed)';
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $revision = $entry->getCurrentRevision();
    $id = activityScreensCall([
        'capability' => 'entries.update',
        'clientLabel' => 'Claude',
        'clientInfoName' => 'claude-ai',
        'arguments' => ['entryId' => $entry->id, 'title' => ['length' => 23], 'apiKey' => '••••••••'],
        'elements' => [
            ['elementId' => $entry->id, 'canonicalId' => $entry->id, 'draftId' => null, 'ownerId' => null, 'siteId' => $entry->siteId, 'type' => Entry::class, 'action' => 'saved', 'revisionId' => $revision->id],
            ['elementId' => 999999, 'canonicalId' => 999999, 'draftId' => null, 'ownerId' => null, 'siteId' => $entry->siteId, 'type' => Entry::class, 'action' => 'deleted', 'revisionId' => null],
        ],
    ]);
    $case->actingAs(Mcp::admin());

    $response = $case->get("/admin/mcp-activity/$id");

    $response->assertOk()
        ->assertSee('entries.update')
        ->assertSee('Claude (reported by the app)')
        ->assertSee('claude-ai 1.0 (reported by the app)')
        ->assertSee('&quot;apiKey&quot;: &quot;••••••••&quot;')
        ->assertSee('&quot;length&quot;: 23')
        ->assertSee(htmlspecialchars($entry->getCpEditUrl()))
        ->assertSee(htmlspecialchars($revision->getCpEditUrl()))
        ->assertSee('999999');
});

it('answers 404 for a call that does not exist', function() {
    $case = activityScreensCase();
    $case->actingAs(Mcp::admin())->withExceptionHandling();

    $case->get('/admin/mcp-activity/987654321')->assertNotFound();
});
