<?php

use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\web\CpScreenResponseBehavior;
use craft\web\TemplateResponseBehavior;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\web\CallFormatter;
use markhuot\craftpest\factories\User as UserFactory;
use markhuot\craftpest\test\TestCase;
use Pest\Support\HigherOrderTapProxy;

// The panel exists only while Craft's authenticated MCP server is on (R35); the test app has no MCP config.
beforeEach(function() {
    $settings = Craft::$app->get('mcp')->getSettings();
    entrySidebarMcpEnabled($settings->enabled);
    $settings->enabled = true;
});

afterEach(function() {
    Craft::$app->get('mcp')->getSettings()->enabled = entrySidebarMcpEnabled();
});

/**
 * Keeps the MCP server setting from before the test, so the test can restore it.
 */
function entrySidebarMcpEnabled(?bool $set = null): bool
{
    static $enabled = false;
    if ($set !== null) {
        $enabled = $set;
    }

    return $enabled;
}

function entrySidebarCase(): TestCase
{
    $proxy = test();
    assert($proxy instanceof HigherOrderTapProxy && $proxy->target instanceof TestCase);

    return $proxy->target;
}

/**
 * @param list<int>|null $siteIds The sites the section is on; the primary site by default.
 */
function entrySidebarSection(?array $siteIds = null): Section
{
    $entries = Craft::$app->getEntries();
    $type = new EntryType(['name' => 'ES page', 'handle' => 'esPage']);
    expect($entries->saveEntryType($type))->toBeTrue();
    $section = new Section([
        'name' => 'ES pages',
        'handle' => 'esPages',
        'type' => Section::TYPE_CHANNEL,
        'enableVersioning' => true,
    ]);
    $section->setSiteSettings(array_map(fn(int $siteId) => new Section_SiteSettings([
        'siteId' => $siteId,
        'enabledByDefault' => true,
        'hasUrls' => false,
    ]), $siteIds ?? [Craft::$app->getSites()->getPrimarySite()->id]));
    $section->setEntryTypes([$type]);
    expect($entries->saveSection($section))->toBeTrue();

    return $section;
}

function entrySidebarEntry(Section $section, string $title = 'Opening hours'): Entry
{
    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => $title]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    return $entry;
}

/**
 * A user who may edit the section's entries, with or without the Access MCP Activity permission.
 *
 * @param list<string> $extraPermissions
 */
function entrySidebarUser(Section $section, bool $mcpActivity, array $extraPermissions = []): User
{
    $user = UserFactory::factory()->set('active', true)->create();
    // Craft keeps its list of known permissions after a test's rollback and silently drops
    // permissions it does not know, such as those of a section created since.
    Craft::$app->getUserPermissions()->reset();
    $permissions = ['accessCp', "viewEntries:$section->uid", "viewPeerEntries:$section->uid", "saveEntries:$section->uid", "savePeerEntries:$section->uid"];
    if ($mcpActivity) {
        $permissions[] = 'accessPlugin-mcp-activity';
    }
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [...$permissions, ...$extraPermissions]);

    return $user;
}

/**
 * @param array<string, mixed> $overrides
 */
function entrySidebarCall(string $date, array $overrides = []): void
{
    (new CallRepository())->save([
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
        'arguments' => [],
        'argumentsHash' => str_repeat('a', 64),
        'elements' => [],
        'durationMs' => 42,
        'dateCreated' => Db::prepareDateForDb(new DateTime($date, new DateTimeZone(Craft::$app->getTimeZone()))),
        ...$overrides,
    ]);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function entrySidebarItem(Entry $entry, array $overrides = []): array
{
    return [
        'elementId' => $entry->id,
        'canonicalId' => $entry->getCanonicalId(),
        'draftId' => null,
        'ownerId' => null,
        'siteId' => $entry->siteId,
        'type' => Entry::class,
        'action' => 'saved',
        'revisionId' => null,
        ...$overrides,
    ];
}

/**
 * The MCP activity panel in the entry edit screen's sidebar, or null when the screen has none.
 */
function entrySidebarPanel(Entry $entry): ?DOMElement
{
    // craft-pest reuses the response object between requests, and a screen behavior left from an earlier
    // request makes the next screen return early with an empty body; see ActivityScreensTest.
    Craft::$app->getResponse()->detachBehavior(CpScreenResponseBehavior::NAME);
    Craft::$app->getResponse()->detachBehavior(TemplateResponseBehavior::NAME);
    // The test app has no pretty URLs, so the CP path is in the `p` parameter.
    parse_str((string)parse_url((string)$entry->getCpEditUrl(), PHP_URL_QUERY), $query);
    $response = entrySidebarCase()->get('/' . $query['p'])->assertOk();
    expect($response->content)->toContain('id="details"');

    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8">' . $response->content);
    $panel = (new DOMXPath($document))->query('//*[@id="mcp-activity-sidebar"]')->item(0);

    return $panel instanceof DOMElement ? $panel : null;
}

/**
 * @return list<DOMElement>
 */
function entrySidebarNodes(DOMElement $panel, string $xpath): array
{
    $nodes = [];
    foreach ((new DOMXPath($panel->ownerDocument))->query($xpath, $panel) as $node) {
        assert($node instanceof DOMElement);
        $nodes[] = $node;
    }

    return $nodes;
}

/**
 * The node's text with runs of ASCII whitespace collapsed; a non-breaking space stays, since it decides wrapping.
 */
function entrySidebarText(DOMNode $node): string
{
    return (string)preg_replace('/[ \t\r\n]+/', ' ', trim($node->textContent, " \t\r\n"));
}

/**
 * The node's text split at its `<wbr>` break opportunities.
 *
 * @return list<string>
 */
function entrySidebarPieces(DOMNode $node): array
{
    $pieces = [''];
    $walk = function(DOMNode $node) use (&$walk, &$pieces) {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $pieces[array_key_last($pieces)] .= $child->textContent;
            } else {
                // libxml's HTML parser does not know `<wbr>` is void and nests the text after it inside it.
                if ($child instanceof DOMElement && $child->tagName === 'wbr') {
                    $pieces[] = '';
                }
                $walk($child);
            }
        }
    };
    $walk($node);

    return array_map(fn(string $piece) => trim((string)preg_replace('/[ \t\r\n]+/', ' ', $piece), ' '), $pieces);
}

function entrySidebarTime(string $date): string
{
    return Craft::$app->getFormatter()->asTime(new DateTime($date, new DateTimeZone(Craft::$app->getTimeZone())), 'short');
}

function entrySidebarDay(string $date): string
{
    return Craft::$app->getFormatter()->asDate(new DateTime($date, new DateTimeZone(Craft::$app->getTimeZone())), 'long');
}

it('shows the latest 5 MCP events grouped by day to permitted users', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    $revision = $entry->getCurrentRevision();
    $nested = entrySidebarEntry($section, 'Other');

    // Of the 7 events, the oldest two fall outside the latest 5, and so does the oldest's day.
    entrySidebarCall('2026-11-20 09:00', ['elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-27 10:00', ['userLabel' => 'older-editor', 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-27 11:00', ['elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 08:00', ['elements' => [entrySidebarItem($entry, ['action' => 'deleted'])]]);
    entrySidebarCall('2026-11-28 09:00', ['elements' => [entrySidebarItem($entry, ['action' => 'restored'])]]);
    entrySidebarCall('2026-11-28 10:00', [
        'userId' => $user->id,
        'clientLabel' => null,
        'clientInfoName' => 'cursor-ide',
        'elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])],
    ]);
    entrySidebarCall('2026-11-28 11:00', ['elements' => [
        entrySidebarItem($entry, ['revisionId' => $revision->id]),
        entrySidebarItem($nested, ['ownerId' => $entry->id]),
    ]]);
    // Another entry owned by this one, or no element at all, is not this entry's activity.
    entrySidebarCall('2026-11-29 12:00', ['elements' => [entrySidebarItem($nested, ['ownerId' => $entry->id])]]);
    entrySidebarCall('2026-11-29 13:00');

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $days = array_map(fn(DOMElement $node) => trim($node->textContent), entrySidebarNodes($panel, './/h3'));
    expect($days)->toBe([entrySidebarDay('2026-11-28'), entrySidebarDay('2026-11-27')]);

    $events = entrySidebarNodes($panel, './/tr[td]');
    expect($events)->toHaveCount(5);
    $texts = array_map(fn(DOMElement $node) => preg_replace('/\s+/', ' ', trim($node->textContent)), $events);
    // Newest first: the revision save, the draft edit, the restore, the delete.
    expect($texts[0])->toContain('saved')->toContain('Claude')
        ->and($texts[1])->toContain('edited a draft')->toContain('cursor-ide')
        ->and($texts[2])->toContain('restored')
        ->and($texts[3])->toContain('deleted')
        ->and($texts[4])->toContain('editor')
        ->and($texts[4])->not->toContain('older-editor');
    expect(implode(' ', $texts))->not->toContain('reported by the app');
});

it('names the user in one sentence with the action, as a plain link without a chip or avatar', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    entrySidebarCall('2026-11-28 10:00', ['userId' => $user->id, 'elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $sentence = entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]')[0];
    $links = entrySidebarNodes($sentence, './a');
    expect(preg_replace('/\s+/', ' ', trim($sentence->textContent)))->toBe($user->getName() . ' saved')
        ->and($links)->toHaveCount(1)
        // The viewer is the user, whose own account Craft links as "myaccount".
        ->and($links[0]->getAttribute('href'))->toBe(UrlHelper::cpUrl('myaccount'))
        ->and(entrySidebarNodes($panel, './/*[@data-id or contains(@class, "chip") or contains(@class, "thumb") or contains(@class, "status")]'))->toBe([]);
});

it('links a draft edit to the draft and a save to its revision, without a chip for the entry itself', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id, 'Draft title');
    $revision = $entry->getCurrentRevision();
    entrySidebarCall('2026-11-28 09:00', ['elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    entrySidebarCall('2026-11-28 11:00', ['elements' => [entrySidebarItem($entry, ['revisionId' => $revision->id])]]);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $links = array_map(
        fn(DOMElement $event) => array_map(
            fn(DOMElement $a) => [trim($a->textContent), $a->getAttribute('href')],
            entrySidebarNodes($event, './/a'),
        ),
        entrySidebarNodes($panel, './/tr[td]'),
    );
    // Newest first: the revision save, the draft edit, the plain save of the entry itself.
    expect($links)->toBe([
        [['revision', (string)$revision->getCpEditUrl()]],
        [['draft', (string)$draft->getCpEditUrl()]],
        [],
    ]);
    $html = $panel->ownerDocument->saveHTML($panel);
    expect($html)->not->toContain('data-id="' . $entry->id . '"')
        ->and($html)->not->toContain('data-id="' . $draft->id . '"')
        ->and($html)->not->toContain('Draft title');
});

it('links to the site-wide list filtered to this entry', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $links = array_map(fn(DOMElement $node) => $node->getAttribute('href'), entrySidebarNodes($panel, './/a'));
    expect($links)->toContain(UrlHelper::cpUrl('mcp-activity', ['elementId' => $entry->id]));
});

it('shows nothing without the permission or without events', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $quiet = entrySidebarEntry($section, 'Quiet');
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, false));
    expect(entrySidebarPanel($entry))->toBeNull();

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    expect(entrySidebarPanel($quiet))->toBeNull();
});

it('labels a restored draft as restoring a draft', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId, 'action' => 'restored'])]]);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $events = entrySidebarNodes($panel, './/tr[td]');
    expect($events)->toHaveCount(1)
        ->and(preg_replace('/\s+/', ' ', trim($events[0]->textContent)))->toContain('restored a draft');
});

it('stops at 5 events when a call names the entry more than once', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);

    // The oldest call holds events 5 and 6: a draft edit and the canonical save it was applied in.
    entrySidebarCall('2026-11-27 09:00', ['elements' => [
        entrySidebarItem($draft, ['draftId' => $draft->draftId]),
        entrySidebarItem($entry),
    ]]);
    // Different users, so the saves are not merged into one row.
    for ($i = 0; $i < 4; $i++) {
        entrySidebarCall(sprintf('2026-11-28 10:%02d', $i), ['userLabel' => "editor-$i", 'elements' => [entrySidebarItem($entry)]]);
    }

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $events = entrySidebarNodes($panel, './/tr[td]');
    expect($events)->toHaveCount(5)
        ->and(preg_replace('/\s+/', ' ', trim($events[4]->textContent)))->toContain('edited a draft');
});

it('names a draft and a user the viewer may not view without a link or their names', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $author = UserFactory::factory()->set('active', true)->create();
    // Another user's draft, which the viewer's rights (no viewPeerEntryDrafts) do not let them see.
    $draft = Craft::$app->getDrafts()->createDraft($entry, $author->id, 'Secret draft name');
    entrySidebarCall('2026-11-28 10:00', [
        'userId' => $author->id,
        'userLabel' => 'stored-label',
        'elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])],
    ]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $html = $panel->ownerDocument->saveHTML($panel);
    $event = entrySidebarNodes($panel, './/tr[td]')[0];
    expect($panel->textContent)->toContain('stored-label')
        // A bare "draft" label without its link tells the viewer nothing the action does not.
        ->and(preg_replace('/\s+/', ' ', trim($event->textContent)))->toMatch('/edited a draft(?! draft)/')
        ->and(entrySidebarNodes($event, './/a'))->toBe([]);
    expect($html)->not->toContain('data-id="' . $author->id . '"')
        ->and($html)->not->toContain('data-id="' . $draft->id . '"')
        ->and($html)->not->toContain('Secret draft name')
        ->and($html)->not->toContain(htmlspecialchars((string)$draft->getCpEditUrl()));
});

it('drops the draft and revision labels once they are gone', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    entrySidebarCall('2026-11-28 11:00', ['elements' => [entrySidebarItem($entry, ['revisionId' => 999999])]]);
    Craft::$app->getElements()->deleteElement($draft, true);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $texts = array_map(fn(DOMElement $node) => preg_replace('/\s+/', ' ', trim($node->textContent)), entrySidebarNodes($panel, './/tr[td]'));
    expect($texts)->toHaveCount(2)
        ->and($texts[0])->not->toContain('revision')
        ->and($texts[1])->toMatch('/edited a draft(?! draft)/')
        ->and(entrySidebarNodes($panel, './/tr[td]//a'))->toBe([]);
});

it('merges consecutive identical events of a day into one row with a count, up to 5 rows', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    $save = ['elements' => [entrySidebarItem($entry)]];
    entrySidebarCall('2026-11-26 09:00', ['userLabel' => 'outside-editor', ...$save]);
    // The same save as the next one, but on another day.
    entrySidebarCall('2026-11-27 23:00', $save);
    entrySidebarCall('2026-11-28 09:00', $save);
    // More draft edits in a row than the panel reads at once, so the count spans its reads.
    for ($i = 0; $i < 30; $i++) {
        entrySidebarCall(sprintf('2026-11-28 10:%02d', $i), ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    }
    entrySidebarCall('2026-11-28 10:40', $save);
    entrySidebarCall('2026-11-28 10:50', $save);
    entrySidebarCall('2026-11-28 11:00', ['clientLabel' => 'Cursor', ...$save]);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $rows = array_map(fn(DOMElement $row) => array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($row, './td[1] | ./td[2]/div[1]'),
    ), entrySidebarNodes($panel, './/tr[td]'));
    // Newest first; a merged row shows the time of its latest event.
    expect($rows)->toBe([
        [entrySidebarTime('2026-11-28 11:00'), 'editor saved'],
        // A non-breaking space keeps the count on the line of the word before it.
        [entrySidebarTime('2026-11-28 10:50'), "editor saved\u{00A0}(2×)"],
        [entrySidebarTime('2026-11-28 10:29'), "editor edited a draft\u{00A0}(30×)"],
        [entrySidebarTime('2026-11-28 09:00'), 'editor saved'],
        [entrySidebarTime('2026-11-27 23:00'), 'editor saved'],
    ]);
});

it('counts a request with several calls as one event before the limit of 5', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    // The oldest event is the 5th once the batch below counts once; the one before it falls outside.
    entrySidebarCall('2026-11-26 09:00', ['userLabel' => 'outside-editor', 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-27 09:00', ['userLabel' => 'oldest-editor', 'elements' => [entrySidebarItem($entry)]]);
    for ($i = 0; $i < 3; $i++) {
        entrySidebarCall(sprintf('2026-11-28 10:%02d', $i), ['userLabel' => "editor-$i", 'elements' => [entrySidebarItem($entry)]]);
    }
    // Every call of a batch stores the elements of the whole request.
    $requestUid = StringHelper::UUID();
    for ($i = 0; $i < 3; $i++) {
        entrySidebarCall('2026-11-28 12:00', ['requestUid' => $requestUid, 'userLabel' => 'batch-editor', 'elements' => [entrySidebarItem($entry)]]);
    }

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $texts = array_map(fn(DOMElement $node) => preg_replace('/\s+/', ' ', trim($node->textContent)), entrySidebarNodes($panel, './/tr[td]'));
    expect($texts)->toHaveCount(5)
        ->and(count(array_filter($texts, fn(string $text) => str_contains($text, 'batch-editor'))))->toBe(1)
        ->and($texts[4])->toContain('oldest-editor');
});

it('shows the panel in Dutch to a Dutch control panel user', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    entrySidebarCall('2026-11-28 11:00', ['elements' => [entrySidebarItem($entry, ['revisionId' => $entry->getCurrentRevision()->id])]]);

    entrySidebarCase()->actingAs($user);
    $language = Craft::$app->language;
    Craft::$app->language = 'nl';
    try {
        $panel = entrySidebarPanel($entry);
    } finally {
        Craft::$app->language = $language;
    }

    expect($panel)->not->toBeNull();
    $text = preg_replace('/\s+/', ' ', (string)$panel?->textContent);
    expect($text)->toContain('MCP-activiteit')
        ->toContain('heeft een concept bewerkt')
        ->toContain('Alle MCP-activiteit van dit item bekijken');
    $links = array_map(fn(DOMElement $a) => trim($a->textContent), entrySidebarNodes($panel, './/tr[td]//a'));
    expect($links)->toBe(['revisie', 'concept']);
});

it('shows the app after "via" on a small line, cut at 30 characters with the full name in its title', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    $longName = 'Tool "<b>" & ' . str_repeat('x', 100);
    entrySidebarCall('2026-11-28 09:00', ['clientLabel' => $longName, 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 10:00', ['clientLabel' => '0', 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 11:00', ['clientLabel' => null, 'clientInfoName' => null, 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 12:00', ['clientLabel' => null, 'clientInfoName' => null, 'elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    entrySidebarCall('2026-11-28 13:00', ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $details = array_map(function(DOMElement $row) {
        $lines = entrySidebarNodes($row, './td[2]/div[contains(concat(" ", @class, " "), " smalltext ")]');

        return $lines === [] ? null : preg_replace('/\s+/', ' ', trim($lines[0]->textContent));
    }, entrySidebarNodes($panel, './/tr[td]'));
    // Newest first; an event without an app or a draft or revision to link has no second line.
    expect($details)->toBe([
        'via Claude · draft',
        'draft',
        null,
        'via 0',
        'via ' . mb_substr($longName, 0, 30) . '…',
    ]);
    $titled = entrySidebarNodes($panel, './/tr[td]/td[2]//*[@title]');
    expect($titled)->toHaveCount(1)
        ->and($titled[0]->getAttribute('title'))->toBe($longName)
        ->and(entrySidebarNodes($panel, './/b'))->toBe([]);
});

it('reads at most 100 calls for a merged count and then shows it as at least 100', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    for ($i = 0; $i < 105; $i++) {
        entrySidebarCall(sprintf('2026-11-28 %02d:%02d', 8 + intdiv($i, 60), $i % 60), ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    }

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe(["editor edited a draft\u{00A0}(100+×)"]);
});

it('counts every call of a run once when a call is logged while the panel reads', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    $edit = ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]];
    for ($i = 0; $i < 30; $i++) {
        entrySidebarCall(sprintf('2026-11-28 10:%02d', $i), $edit);
    }
    // An agent's next edit lands after the panel's first read and before its second.
    Craft::$container->set(CallRepository::class, new class ($edit) extends CallRepository {
        private bool $logged = false;

        public function __construct(private readonly array $edit)
        {
        }

        public function forElement(int $canonicalId, int $limit = 25, ?int $beforeId = null): array
        {
            $calls = parent::forElement($canonicalId, $limit, $beforeId);
            if (!$this->logged) {
                $this->logged = true;
                entrySidebarCall('2026-11-28 10:45', $this->edit);
            }

            return $calls;
        }
    });

    entrySidebarCase()->actingAs($user);
    try {
        $panel = entrySidebarPanel($entry);
    } finally {
        Craft::$container->clear(CallRepository::class);
    }

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe(["editor edited a draft\u{00A0}(30×)"]);
});

it('keeps edits to one draft on two sites in separate rows, each linking to its own site', function() {
    $sites = Craft::$app->getSites();
    $primary = $sites->getPrimarySite();
    $second = new craft\models\Site([
        'groupId' => $primary->groupId,
        'name' => 'ES second',
        'handle' => 'esSecond',
        'language' => 'nl',
        'hasUrls' => false,
    ]);
    expect($sites->saveSite($second))->toBeTrue();
    // Craft keeps its sites, and whether there are several, in memory past the test's rollback, so the site goes
    // before the next test and both are read again.
    try {
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        $links = entrySidebarTwoSiteDraftLinks($primary, $second);
    } finally {
        $sites->deleteSite($second);
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
    }

    expect($links[0])->toBe([$links['expected'][0]])
        ->and($links[1])->toBe([$links['expected'][1]])
        ->and($links[0])->not->toBe($links[1]);
});

/**
 * The links of the panel's rows after consecutive edits to one draft on two sites, and the draft's edit URLs on
 * the second and the first site.
 *
 * @return array<int|string, list<string>>
 */
function entrySidebarTwoSiteDraftLinks(craft\models\Site $primary, craft\models\Site $second): array
{
    $section = entrySidebarSection([$primary->id, $second->id]);
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true, ["editSite:$primary->uid", "editSite:$second->uid"]);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    $secondDraft = Entry::find()->drafts()->id($draft->id)->siteId($second->id)->status(null)->one();
    expect($secondDraft)->not->toBeNull();
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]);
    entrySidebarCall('2026-11-28 10:05', ['elements' => [entrySidebarItem($secondDraft, ['draftId' => $draft->draftId])]]);

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $links = array_map(
        fn(DOMElement $event) => array_map(fn(DOMElement $a) => $a->getAttribute('href'), entrySidebarNodes($event, './/a')),
        entrySidebarNodes($panel, './/tr[td]'),
    );
    expect($links)->toHaveCount(2);
    $links['expected'] = [(string)$secondDraft->getCpEditUrl(), (string)$draft->getCpEditUrl()];

    return $links;
}

it('lets a long unbroken user name wrap at break opportunities, without inline styles', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $label = str_repeat('a', 60) . '<b>&' . str_repeat('c', 56);
    entrySidebarCall('2026-11-28 10:00', ['userLabel' => $label, 'elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $sentence = entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]')[0];
    expect(mb_strlen($label))->toBe(120)
        ->and(trim($sentence->textContent))->toBe($label . ' saved')
        ->and(entrySidebarNodes($sentence, './/wbr'))->not->toBe([])
        ->and(entrySidebarNodes($sentence, './/b'))->toBe([])
        ->and(entrySidebarNodes($panel, './/*[@style]'))->toBe([]);
});

it('keeps names up to 22 characters whole and breaks longer ones after their separators', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $dotted = 'assistant.contentteam.lameco.example.org';
    entrySidebarCall('2026-11-28 09:00', ['userLabel' => $dotted, 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 10:00', ['userLabel' => 'Integrations', 'elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $sentences = entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]');
    expect(mb_strlen($dotted))->toBe(40)
        ->and(entrySidebarPieces($sentences[0]))->toBe(['Integrations saved'])
        ->and(entrySidebarPieces($sentences[1]))->toBe(['assistant.', 'contentteam.', 'lameco.', 'example.', 'org saved']);
});

it('keeps the ellipsis of a cut app name on the line of the character before it', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    // Cut after its dot, the name's only separator would put a break right before the ellipsis.
    entrySidebarCall('2026-11-28 09:00', ['clientLabel' => str_repeat('a', 29) . '.' . str_repeat('b', 10), 'elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $app = entrySidebarNodes($panel, './/tr[td]/td[2]//*[@title]');
    expect($app)->toHaveCount(1)
        ->and(entrySidebarPieces($app[0]))->toBe([str_repeat('a', 22), str_repeat('a', 7) . '.…']);
});

it('breaks a long piece between separators every 22 characters', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    entrySidebarCall('2026-11-28 09:00', ['userLabel' => 'a.' . str_repeat('W', 60), 'elements' => [entrySidebarItem($entry)]]);
    entrySidebarCall('2026-11-28 10:00', ['userLabel' => 'info@averyverylongcompanynameexample.nl', 'elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $sentences = entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]');
    expect(entrySidebarPieces($sentences[0]))->toBe(['info@', 'averyverylongcompanyna', 'meexample.', 'nl saved'])
        ->and(entrySidebarPieces($sentences[1]))->toBe(['a.', str_repeat('W', 22), str_repeat('W', 22), str_repeat('W', 16) . ' saved']);
});

it('never puts a break opportunity in or next to whitespace', function() {
    $html = (new CallFormatter())->breakableHtml('ab' . str_repeat(' ', 30) . 'cd ' . str_repeat('x', 30) . "\t" . str_repeat('y', 25) . '.z');

    expect($html)->toContain('<wbr>')
        ->and($html)->not->toMatch('/\s<wbr>|<wbr>\s/u')
        ->and(str_replace('<wbr>', '', $html))->toBe('ab' . str_repeat(' ', 30) . 'cd ' . str_repeat('x', 30) . "\t" . str_repeat('y', 25) . '.z');
});

it('shows every complete run when the call past the 100-call cap starts another run', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    // Oldest first: a save by another user, 30 saves, then 70 draft edits; the 101st call is the other user's save.
    $calls = [
        ['userLabel' => 'writer', 'elements' => [entrySidebarItem($entry)]],
        ...array_fill(0, 30, ['elements' => [entrySidebarItem($entry)]]),
        ...array_fill(0, 70, ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]),
    ];
    foreach ($calls as $i => $overrides) {
        entrySidebarCall(sprintf('2026-11-28 %02d:%02d', 8 + intdiv($i, 60), $i % 60), $overrides);
    }

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe([
        "editor edited a draft\u{00A0}(70×)",
        "editor saved\u{00A0}(30×)",
    ]);
});

it('shows a run of 100 calls with its exact count when an older call starts another run', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    entrySidebarCall('2026-11-28 07:00', ['userLabel' => 'writer', 'elements' => [entrySidebarItem($entry)]]);
    for ($i = 0; $i < 100; $i++) {
        entrySidebarCall(sprintf('2026-11-28 %02d:%02d', 8 + intdiv($i, 60), $i % 60), ['elements' => [entrySidebarItem($entry)]]);
    }

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe(["editor saved\u{00A0}(100×)"]);
});

it('shows a run of exactly 100 calls with its exact count', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    for ($i = 0; $i < 100; $i++) {
        entrySidebarCall(sprintf('2026-11-28 %02d:%02d', 8 + intdiv($i, 60), $i % 60), ['elements' => [entrySidebarItem($entry)]]);
    }

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe(["editor saved\u{00A0}(100×)"]);
});

it('leaves out a run the 100-call cap cuts off after complete rows', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    $draft = Craft::$app->getDrafts()->createDraft($entry, $user->id);
    // Oldest first: 5 saves by another user, 39 saves, then 60 draft edits; the cap cuts the oldest run after its first call.
    $calls = [
        ...array_fill(0, 5, ['userLabel' => 'writer', 'elements' => [entrySidebarItem($entry)]]),
        ...array_fill(0, 39, ['elements' => [entrySidebarItem($entry)]]),
        ...array_fill(0, 60, ['elements' => [entrySidebarItem($draft, ['draftId' => $draft->draftId])]]),
    ];
    foreach ($calls as $i => $overrides) {
        entrySidebarCall(sprintf('2026-11-28 %02d:%02d', 8 + intdiv($i, 60), $i % 60), $overrides);
    }

    entrySidebarCase()->actingAs($user);
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe([
        "editor edited a draft\u{00A0}(60×)",
        "editor saved\u{00A0}(39×)",
    ]);
});

it('looks at most 5 calls past the 100-call cap for one that continues the last run', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    // Oldest first: a call continuing the run, 12 unusable calls, then a run of 100 calls.
    entrySidebarCall('2026-11-28 06:00', ['elements' => [entrySidebarItem($entry)]]);
    for ($i = 0; $i < 12; $i++) {
        entrySidebarCall(sprintf('2026-11-28 07:%02d', $i), ['userLabel' => 'unusable', 'elements' => [entrySidebarItem($entry)]]);
    }
    for ($i = 0; $i < 100; $i++) {
        entrySidebarCall(sprintf('2026-11-28 %02d:%02d', 8 + intdiv($i, 60), $i % 60), ['elements' => [entrySidebarItem($entry)]]);
    }
    // The unusable calls come back without an item about the entry, and every read is counted.
    $repository = new class () extends CallRepository {
        public int $reads = 0;

        public function forElement(int $canonicalId, int $limit = 25, ?int $beforeId = null): array
        {
            $this->reads++;

            return array_map(
                fn(array $call) => $call['userLabel'] === 'unusable' ? [...$call, 'elements' => []] : $call,
                parent::forElement($canonicalId, $limit, $beforeId),
            );
        }
    };
    Craft::$container->set(CallRepository::class, $repository);

    entrySidebarCase()->actingAs($user);
    try {
        $panel = entrySidebarPanel($entry);
    } finally {
        Craft::$container->clear(CallRepository::class);
    }

    expect($panel)->not->toBeNull();
    $rows = array_map(
        fn(DOMElement $node) => entrySidebarText($node),
        entrySidebarNodes($panel, './/tr[td]/td[2]/div[1]'),
    );
    expect($rows)->toBe(["editor saved\u{00A0}(100×)"])
        ->and($repository->reads)->toBeLessThanOrEqual(5);
});

it('never starts a segment with the ellipsis inside a long piece', function() {
    $html = (new CallFormatter())->breakableHtml('a.' . str_repeat('W', 22) . '…' . str_repeat('W', 22) . '.nl');
    $segments = explode('<wbr>', $html);

    expect(implode('', $segments))->toBe('a.' . str_repeat('W', 22) . '…' . str_repeat('W', 22) . '.nl')
        ->and(max(array_map(fn(string $segment) => grapheme_strlen($segment), $segments)))->toBeLessThanOrEqual(23)
        ->and(array_filter($segments, fn(string $segment) => str_starts_with($segment, '…')))->toBe([]);
});

it('hides the panel while Craft\'s MCP server is off', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    $user = entrySidebarUser($section, true);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($entry)]]);
    entrySidebarCase()->actingAs($user);
    $settings = Craft::$app->get('mcp')->getSettings();

    expect(entrySidebarPanel($entry))->not->toBeNull();

    $settings->enabled = false;
    try {
        $panel = entrySidebarPanel($entry);
    } finally {
        $settings->enabled = true;
    }

    expect($panel)->toBeNull();
});

it('renders the panel as a headed sidebar block with its events and the link to the list', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($entry)]]);

    entrySidebarCase()->actingAs(entrySidebarUser($section, true));
    $panel = entrySidebarPanel($entry);

    expect($panel)->not->toBeNull();
    $legends = entrySidebarNodes($panel, './legend');
    $events = array_map(fn(DOMElement $node) => preg_replace('/\s+/', ' ', trim($node->textContent)), entrySidebarNodes($panel, './/tr[td]'));
    expect($legends)->toHaveCount(1)
        ->and(trim($legends[0]->textContent))->toBe('MCP activity')
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toContain('editor saved')
        ->and(entrySidebarNodes($panel, './/a[contains(., "View all MCP activity")]'))->toHaveCount(1);
});

it('places the panel after the sidebar blocks other plugins register while plugins load', function() {
    $section = entrySidebarSection();
    $entry = entrySidebarEntry($section);
    entrySidebarCall('2026-11-28 10:00', ['elements' => [entrySidebarItem($entry)]]);

    // Replays application start-up: this plugin's init, then another plugin's sidebar handler added in a
    // Plugins::EVENT_AFTER_LOAD_PLUGINS listener (as SEOmatic does), then Craft's end of initialisation.
    $classEvents = new ReflectionProperty(yii\base\Event::class, '_events');
    $componentEvents = new ReflectionProperty(yii\base\Component::class, '_events');
    $initialized = new ReflectionProperty(craft\web\Application::class, '_isInitialized');
    $plugins = Craft::$app->getPlugins();
    $savedClassEvents = $classEvents->getValue();
    $savedAppEvents = $componentEvents->getValue(Craft::$app);
    $savedPluginsEvents = $componentEvents->getValue($plugins);
    try {
        // Start-up already ran in this test app: drop its sidebar handlers and init callbacks before replaying it.
        yii\base\Event::off(Entry::class, craft\base\Element::EVENT_DEFINE_SIDEBAR_HTML);
        Craft::$app->off(craft\web\Application::EVENT_INIT);
        $plugins->off(craft\services\Plugins::EVENT_AFTER_LOAD_PLUGINS);
        $initialized->setValue(Craft::$app, false);
        lameco\mcpactivity\Plugin::getInstance()->init();
        $plugins->on(craft\services\Plugins::EVENT_AFTER_LOAD_PLUGINS, function() {
            yii\base\Event::on(Entry::class, craft\base\Element::EVENT_DEFINE_SIDEBAR_HTML, function(craft\events\DefineHtmlEvent $event) {
                $event->html .= '<fieldset id="other-plugin-sidebar"></fieldset>';
            });
        });
        $plugins->trigger(craft\services\Plugins::EVENT_AFTER_LOAD_PLUGINS);
        $initialized->setValue(Craft::$app, true);
        Craft::$app->trigger(craft\web\Application::EVENT_INIT);

        entrySidebarCase()->actingAs(entrySidebarUser($section, true));
        $panel = entrySidebarPanel($entry);
    } finally {
        $classEvents->setValue(null, $savedClassEvents);
        $componentEvents->setValue(Craft::$app, $savedAppEvents);
        $componentEvents->setValue($plugins, $savedPluginsEvents);
        $initialized->setValue(Craft::$app, true);
    }

    expect($panel)->not->toBeNull();
    $ids = array_map(
        fn(DOMElement $node) => $node->getAttribute('id'),
        entrySidebarNodes($panel, '//*[@id="other-plugin-sidebar" or @id="mcp-activity-sidebar"]'),
    );
    expect($ids)->toBe(['other-plugin-sidebar', 'mcp-activity-sidebar']);
});
