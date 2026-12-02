<?php

use craft\elements\Entry;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\web\CpScreenResponseBehavior;
use craft\web\TemplateResponseBehavior;
use craft\web\twig\variables\Cp as CpVariable;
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
    // The screens exist only while Craft's authenticated MCP server is on (R35); the test app has no MCP config.
    $settings = Craft::$app->get('mcp')->getSettings();
    activityScreensMcpEnabled($settings->enabled);
    $settings->enabled = true;
});

afterEach(function() {
    Craft::$app->get('mcp')->getSettings()->enabled = activityScreensMcpEnabled();
});

/**
 * Keeps the MCP server setting from before the test, so the test can restore it.
 */
function activityScreensMcpEnabled(?bool $set = null): bool
{
    static $enabled = false;
    if ($set !== null) {
        $enabled = $set;
    }

    return $enabled;
}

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
        ->assertSee('Claude')
        ->assertSee('claude-ai 1.0')
        ->assertSee('&quot;apiKey&quot;: &quot;••••••••&quot;')
        ->assertSee('&quot;length&quot;: 23')
        ->assertSee(htmlspecialchars($entry->getCpEditUrl()))
        ->assertSee(htmlspecialchars($revision->getCpEditUrl()))
        ->assertSee('999999');
    // The app names are self-reported; the screen says so once, under the app fields.
    expect(substr_count($response->content, 'App name as reported by the app; not verified.'))->toBe(1);
    expect($response->content)->not->toContain('(reported by the app)');
});

it('answers 404 for a call that does not exist', function() {
    $case = activityScreensCase();
    $case->actingAs(Mcp::admin())->withExceptionHandling();

    $case->get('/admin/mcp-activity/987654321')->assertNotFound();
});

it('keeps the active search when the filters are applied', function() {
    $case = activityScreensCase();
    $match = activityScreensCall(['clientLabel' => 'Windsurf', 'outcome' => 'toolError']);
    activityScreensCall(['clientLabel' => 'Windsurf', 'outcome' => 'success']);
    activityScreensCall(['clientLabel' => 'Cursor', 'outcome' => 'toolError']);
    $case->actingAs(Mcp::admin());

    $case->get('/admin/mcp-activity?search=windsurf')
        ->assertOk()
        ->assertSee('name="search" value="windsurf"', false);
    expect(activityScreensIds(activityScreensTableData(['search' => 'windsurf', 'outcome' => 'toolError'])))->toBe([$match]);
});

it('links a draft edit to the draft, not to the canonical entry', function() {
    $case = activityScreensCase();
    $entry = activityScreensEntry();
    $draft = Craft::$app->getDrafts()->createDraft($entry, Mcp::admin()->id);
    $id = activityScreensCall(['elements' => [
        ['elementId' => $draft->id, 'canonicalId' => $entry->id, 'draftId' => $draft->draftId, 'ownerId' => null, 'siteId' => $entry->siteId, 'type' => Entry::class, 'action' => 'saved', 'revisionId' => null],
    ]]);
    $case->actingAs(Mcp::admin());

    $html = $case->get("/admin/mcp-activity/$id")->assertOk()->content;
    preg_match_all('~<tr>\s*<td>.*?</td>\s*<td>(.*?)</td>\s*<td>(.*?)</td>~s', $html, $cells);

    expect($cells[2][0] ?? '')->toContain(htmlspecialchars($draft->getCpEditUrl()))
        ->and($cells[1][0] ?? '')->toContain(htmlspecialchars($entry->getCpEditUrl()));
});

it('shows a trashed element as trashed, not as gone', function() {
    $case = activityScreensCase();
    $entry = activityScreensEntry();
    expect(Craft::$app->getElements()->deleteElement($entry))->toBeTrue();
    $id = activityScreensCall(['elements' => [
        ['elementId' => $entry->id, 'canonicalId' => $entry->id, 'draftId' => null, 'ownerId' => null, 'siteId' => $entry->siteId, 'type' => Entry::class, 'action' => 'deleted', 'revisionId' => null],
    ]]);
    $case->actingAs(Mcp::admin());

    $case->get("/admin/mcp-activity/$id")
        ->assertOk()
        ->assertSee('data-id="' . $entry->id . '"', false)
        ->assertSee('data-trashed', false)
        ->assertDontSee('no longer exists');
});

it('ignores a date filter that is not a plain date', function() {
    $case = activityScreensCase();
    $id = activityScreensCall(['dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    $case->actingAs(Mcp::admin());

    $trailing = activityScreensTableData(['from' => "2026-12-01\0"]);
    $trailing->assertOk();
    $embedded = activityScreensTableData(['from' => "2026-12\0-01", 'to' => "2026-12-01\0x"]);
    $embedded->assertOk();

    expect(activityScreensIds($embedded))->toBe([$id]);
});

it('offers each user once in the user filter, under their latest name', function() {
    $case = activityScreensCase();
    $editor = UserFactory::factory()->set('active', true)->create();
    activityScreensCall(['userId' => $editor->id, 'userLabel' => 'zed-old', 'dateCreated' => activityScreensAt('2026-10-01 12:00')]);
    activityScreensCall(['userId' => $editor->id, 'userLabel' => 'amy-new', 'dateCreated' => activityScreensAt('2026-10-02 12:00')]);
    activityScreensCall(['userId' => $editor->id, 'userLabel' => 'amy-new', 'dateCreated' => activityScreensAt('2026-10-03 12:00')]);
    $case->actingAs(Mcp::admin());

    $html = $case->get('/admin/mcp-activity')->assertOk()->content;

    expect(substr_count($html, 'value="' . $editor->id . '"'))->toBe(1)
        ->and($html)->toContain('amy-new')
        ->and($html)->not->toContain('zed-old');
});

it('filters on the app name a row shows when the app gave no client label', function() {
    $case = activityScreensCase();
    $fallback = activityScreensCall(['clientLabel' => '', 'clientInfoName' => 'cursor-ide', 'clientInfoVersion' => '2.0']);
    activityScreensCall(['clientLabel' => 'Claude']);
    $case->actingAs(Mcp::admin());

    $html = $case->get('/admin/mcp-activity')->assertOk()->content;
    $response = activityScreensTableData(['client' => 'cursor-ide']);
    $rows = $response->json()->json('data');

    expect($html)->toContain('value="cursor-ide"')
        ->and(array_column($rows, 'id'))->toBe([$fallback])
        ->and($rows[0]['app'] ?? null)->toBe('cursor-ide');
    // The App filter shows the name alone; the detail screen carries the self-reported note.
    expect($html)->not->toContain('reported by the app');
});

it('shows and filters an app that calls itself "0" by that name', function() {
    $case = activityScreensCase();
    $zero = activityScreensCall(['clientLabel' => '0', 'clientInfoName' => 'cursor-ide']);
    activityScreensCall(['clientLabel' => 'Claude']);
    $case->actingAs(Mcp::admin());

    $rows = activityScreensTableData(['client' => '0'])->json()->json('data');
    $view = activityScreensCase()->get("/admin/mcp-activity/$zero")->assertOk()->content;

    expect(array_column($rows, 'id'))->toBe([$zero])
        ->and($rows[0]['app'] ?? null)->toBe('0')
        ->and($view)->toMatch('#App</th>\s*<td>0</td>#')
        ->toContain('App name as reported by the app; not verified.');
});

it('notes the self-reported app name for an app called "0" that sent no client info', function() {
    $case = activityScreensCase();
    $id = activityScreensCall(['clientLabel' => '0', 'clientInfoName' => null, 'clientInfoVersion' => null]);
    $case->actingAs(Mcp::admin());

    expect($case->get("/admin/mcp-activity/$id")->assertOk()->content)
        ->toContain('App name as reported by the app; not verified.');
});

it('matches a stored app label with surrounding spaces by its exact option value', function() {
    $case = activityScreensCase();
    $spaced = activityScreensCall(['clientLabel' => ' spaced ']);
    activityScreensCall(['clientLabel' => 'spaced']);
    $case->actingAs(Mcp::admin());

    $rows = activityScreensTableData(['client' => ' spaced '])->json()->json('data');

    expect(array_column($rows, 'id'))->toBe([$spaced]);
});

it('names elements and users the viewer may not view only by type and ID', function() {
    $case = activityScreensCase();
    $entry = activityScreensEntry();
    $entry->title = 'Opening hours (changed)';
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
    $revision = $entry->getCurrentRevision();
    $author = UserFactory::factory()->set('active', true)->create();
    $id = activityScreensCall([
        'userId' => $author->id,
        'userLabel' => 'stored-label',
        'elements' => [
            ['elementId' => $entry->id, 'canonicalId' => $entry->id, 'draftId' => null, 'ownerId' => null, 'siteId' => $entry->siteId, 'type' => Entry::class, 'action' => 'saved', 'revisionId' => $revision->id],
        ],
    ]);
    // Access to the log, but no rights on the entry's section and none to view users.
    $viewer = UserFactory::factory()->set('active', true)->create();
    Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, ['accessCp', 'accessPlugin-mcp-activity']);
    $case->actingAs($viewer);

    $html = $case->get("/admin/mcp-activity/$id")->assertOk()->content;
    $elements = substr($html, (int)strpos($html, 'class="data fullwidth"', (int)strpos($html, 'class="data fullwidth"') + 1));

    expect($html)->toContain('stored-label')
        ->and($elements)->toContain("Entry #$entry->id")
        ->and($elements)->toContain("Entry #$revision->id");
    expect($html)->not->toContain('data-id="' . $author->id . '"')
        ->and($html)->not->toContain('Opening hours')
        ->and($html)->not->toContain(htmlspecialchars((string)$entry->getCpEditUrl()))
        ->and($html)->not->toContain(htmlspecialchars((string)$revision->getCpEditUrl()))
        ->and($elements)->not->toContain('data-id="' . $entry->id . '"');
});

it('says when a call shares its elements and duration with the other calls of its request', function() {
    $case = activityScreensCase();
    $requestUid = StringHelper::UUID();
    $batched = activityScreensCall(['requestUid' => $requestUid]);
    // Rows of one request are written one by one; a second and third share the request's UID.
    (new CallRepository())->save(['requestUid' => $requestUid, 'method' => 'tools/call', 'outcome' => 'success']);
    (new CallRepository())->save(['requestUid' => $requestUid, 'method' => 'tools/call', 'outcome' => 'success']);
    $single = activityScreensCall();
    $case->actingAs(Mcp::admin());

    $batchedHtml = $case->get("/admin/mcp-activity/$batched")->assertOk()->content;
    Craft::$app->getResponse()->detachBehavior(CpScreenResponseBehavior::NAME);
    Craft::$app->getResponse()->detachBehavior(TemplateResponseBehavior::NAME);
    $singleHtml = $case->get("/admin/mcp-activity/$single")->assertOk()->content;

    expect(substr_count($batchedHtml, 'Shared by the 3 calls of this request'))->toBe(2)
        ->and($singleHtml)->not->toContain('Shared by the');
});

it('lists nested elements under their owner', function() {
    $case = activityScreensCase();
    $owner = activityScreensEntry();
    $nested = new Entry(['sectionId' => $owner->sectionId, 'typeId' => $owner->typeId, 'title' => 'Nested block']);
    expect(Craft::$app->getElements()->saveElement($nested))->toBeTrue();
    $orphan = new Entry(['sectionId' => $owner->sectionId, 'typeId' => $owner->typeId, 'title' => 'Orphan block']);
    expect(Craft::$app->getElements()->saveElement($orphan))->toBeTrue();
    $item = fn(Entry $entry, ?int $ownerId) => ['elementId' => $entry->id, 'canonicalId' => $entry->id, 'draftId' => null, 'ownerId' => $ownerId, 'siteId' => $entry->siteId, 'type' => Entry::class, 'action' => 'saved', 'revisionId' => null];
    $id = activityScreensCall(['elements' => [$item($nested, $owner->id), $item($owner, null), $item($orphan, 999999)]]);
    $case->actingAs(Mcp::admin());

    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8">' . $case->get("/admin/mcp-activity/$id")->assertOk()->content);
    $xpath = new DOMXPath($document);
    $groups = [];
    foreach ($xpath->query('//table[thead/tr/th]/tbody') as $tbody) {
        $heading = $xpath->query('./tr/th[@scope="rowgroup"]', $tbody)->item(0);
        $ids = [];
        foreach ($xpath->query('./tr/td[2]//*[@data-id]', $tbody) as $chip) {
            assert($chip instanceof DOMElement);
            $ids[] = (int)$chip->getAttribute('data-id');
        }
        $ownerChip = $heading === null ? null : $xpath->query('.//*[@data-id]', $heading)->item(0);
        $groups[] = [
            'owner' => $heading === null ? null : ($ownerChip instanceof DOMElement ? (int)$ownerChip->getAttribute('data-id') : 0),
            'ownerText' => $heading === null ? null : preg_replace('/\s+/', ' ', trim($heading->textContent)),
            'elements' => $ids,
        ];
    }

    expect($groups)->toHaveCount(3)
        ->and($groups[0])->toMatchArray(['owner' => null, 'elements' => [$owner->id]])
        ->and($groups[1])->toMatchArray(['owner' => $owner->id, 'elements' => [$nested->id]])
        ->and($groups[2]['owner'])->toBe(0)
        ->and($groups[2]['ownerText'])->toContain('999999')->toContain('no longer exists')
        ->and($groups[2]['elements'])->toBe([$orphan->id]);
});

it('searches the app name a row shows, also when the app gave no client label', function() {
    $case = activityScreensCase();
    $unnamed = activityScreensCall(['clientLabel' => null, 'clientInfoName' => 'windsurf-ide']);
    $emptyName = activityScreensCall(['clientLabel' => '', 'clientInfoName' => 'windsurf-cli']);
    // The App column shows the client label here, not the self-reported name.
    activityScreensCall(['clientLabel' => 'Cursor', 'clientInfoName' => 'windsurf-shadow']);
    $case->actingAs(Mcp::admin());

    expect(activityScreensIds(activityScreensTableData(['search' => 'windsurf'])))->toEqualCanonicalizing([$unnamed, $emptyName]);
});


it('shows the list in Dutch to a Dutch control panel user', function() {
    $case = activityScreensCase();
    activityScreensCall();
    $case->actingAs(Mcp::admin());
    $language = Craft::$app->language;
    Craft::$app->language = 'nl';

    try {
        $html = $case->get('/admin/mcp-activity')->assertOk()->content;
        $rows = activityScreensTableData()->json()->json('data');
    } finally {
        Craft::$app->language = $language;
    }

    expect($html)->toContain('Filters toepassen')
        ->toContain('Resultaat')
        ->toContain('Nog geen MCP-aanroepen gelogd.')
        ->and($rows[0]['outcome'] ?? null)->toBe('Geslaagd');
});

it('shows its own messages for a missing response in Dutch, and an app\'s error text as sent', function() {
    $case = activityScreensCase();
    $unreadable = activityScreensCall(['outcome' => 'protocolError', 'errorMessage' => 'No readable response']);
    $missing = activityScreensCall(['outcome' => 'protocolError', 'errorMessage' => 'No response']);
    $tool = activityScreensCall(['outcome' => 'toolError', 'errorMessage' => 'No response']);
    $case->actingAs(Mcp::admin());
    $language = Craft::$app->language;
    Craft::$app->language = 'nl';

    try {
        $pages = array_map(function(int $id) use ($case) {
            // Each screen needs a response without the previous screen's behavior; see beforeEach.
            Craft::$app->getResponse()->detachBehavior(CpScreenResponseBehavior::NAME);

            return (string)$case->get("/admin/mcp-activity/$id")->assertOk()->content;
        }, [$unreadable, $missing, $tool]);
    } finally {
        Craft::$app->language = $language;
    }

    expect($pages[0])->toContain('Geen leesbaar antwoord')
        ->and($pages[1])->toContain('Geen antwoord')
        ->and($pages[2])->toMatch('#<td>No response</td>#');
    expect((new CallRepository())->query()->select('errorMessage')->where(['id' => $missing])->scalar())->toBe('No response');
});

it('hides the nav item and answers 404 while Craft\'s MCP server is off, keeping the calls', function() {
    $case = activityScreensCase();
    $id = activityScreensCall();
    $user = UserFactory::factory()->set('active', true)->create();
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'accessPlugin-mcp-activity']);
    $case->actingAs($user)->withExceptionHandling();
    $navLabels = fn() => array_column((new CpVariable())->nav(), 'label');
    $settings = Craft::$app->get('mcp')->getSettings();

    expect($navLabels())->toContain('MCP activity');

    $settings->enabled = false;
    try {
        $labels = $navLabels();
        $index = $case->get('/admin/mcp-activity')->getStatusCode();
        $data = activityScreensTableData()->getStatusCode();
        $view = $case->get("/admin/mcp-activity/$id")->getStatusCode();
    } finally {
        $settings->enabled = true;
    }

    expect($labels)->not->toContain('MCP activity')
        ->and([$index, $data, $view])->toBe([404, 404, 404])
        ->and((new CallRepository())->query()->where(['id' => $id])->exists())->toBeTrue();
});

it('marks the nav item with the clock (history) glyph', function() {
    $user = UserFactory::factory()->set('active', true)->create();
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', 'accessPlugin-mcp-activity']);
    activityScreensCase()->actingAs($user);

    $items = array_values(array_filter((new CpVariable())->nav(), fn(array $item) => $item['label'] === 'MCP activity'));

    expect($items)->toHaveCount(1)
        ->and((string)Cp::iconSvg($items[0]['icon']))->toBe((string)Cp::iconSvg('clock-rotate-left'));
});
