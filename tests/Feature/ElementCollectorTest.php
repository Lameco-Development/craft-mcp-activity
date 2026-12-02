<?php

use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\events\ElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\services\Drafts;
use craft\services\Elements;
use lameco\mcpactivity\log\ElementCollector;

/**
 * A channel in two sites whose entries carry a Matrix field of nested entries.
 *
 * @return array{section: Section, secondSite: Site}
 */
function elementCollectorContent(): array
{
    $sites = Craft::$app->getSites();
    $secondSite = new Site([
        'groupId' => $sites->getPrimarySite()->groupId,
        'name' => 'Second',
        'handle' => 'ecSecond',
        'language' => 'nl',
        'hasUrls' => true,
        'baseUrl' => '@web/nl',
    ]);
    expect($sites->saveSite($secondSite))->toBeTrue();
    // Element queries filter by site only while getIsMultiSite(false, true) is true, which Craft
    // memoizes per process and saveSite() does not refresh (Sites::refreshSites() refreshes only
    // the flag without trashed sites). Any earlier query in the run leaves it false.
    Craft::$app->getIsMultiSite(true, true);

    $entries = Craft::$app->getEntries();
    $blockType = new EntryType(['name' => 'EC block', 'handle' => 'ecBlock']);
    expect($entries->saveEntryType($blockType))->toBeTrue();

    $matrix = new Matrix(['name' => 'EC blocks', 'handle' => 'ecBlocks']);
    $matrix->setEntryTypes([$blockType]);
    expect(Craft::$app->getFields()->saveField($matrix))->toBeTrue();

    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'name' => 'Content',
        'layout' => $layout,
        'elements' => [new CustomField($matrix)],
    ])]);
    $pageType = new EntryType(['name' => 'EC page', 'handle' => 'ecPage']);
    $pageType->setFieldLayout($layout);
    expect($entries->saveEntryType($pageType))->toBeTrue();

    $section = new Section([
        'name' => 'EC pages',
        'handle' => 'ecPages',
        'type' => Section::TYPE_CHANNEL,
        'propagationMethod' => PropagationMethod::All,
        'enableVersioning' => true,
    ]);
    $section->setSiteSettings(array_map(fn(Site $site) => new Section_SiteSettings([
        'siteId' => $site->id,
        'enabledByDefault' => true,
        'hasUrls' => false,
    ]), [$sites->getPrimarySite(), $secondSite]));
    $section->setEntryTypes([$pageType]);
    expect($entries->saveSection($section))->toBeTrue();

    return ['section' => $section, 'secondSite' => $secondSite];
}

function elementCollectorEntry(Section $section, string $title = 'Page'): Entry
{
    $entry = new Entry([
        'sectionId' => $section->id,
        'typeId' => $section->getEntryTypes()[0]->id,
        'title' => $title,
    ]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    return $entry;
}

/**
 * Craft reuses the last revision when it was created in the same second as the entry's update
 * (`Revisions::createRevision()`), so a test that saves twice ages the existing revisions first.
 */
function elementCollectorAgeRevisions(Entry $entry): void
{
    $revisionIds = Entry::find()->revisionOf($entry->id)->status(null)->site('*')->ids();
    Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $revisionIds]);
}

function elementCollectorRefetch(Entry $entry): Entry
{
    return Entry::find()->id($entry->id)->status(null)->one();
}

it('records nothing outside start and stop', function() {
    ['section' => $section] = elementCollectorContent();
    $collector = new ElementCollector();

    elementCollectorEntry($section, 'Before');
    $collector->start('Claude');
    $collector->stop();
    $after = elementCollectorEntry($section, 'After');

    // The note handler acts whether or not the collector is collecting, so a note on a save after
    // stop() shows that a listener stayed attached; start() resets the items, so they cannot.
    expect(elementCollectorRefetch($after)->getCurrentRevision()->revisionNotes)->toBeNull();

    $collector->start('Claude');
    expect($collector->stop())->toBe([]);
});

it('records one item for an entry saved in two sites', function() {
    ['section' => $section] = elementCollectorContent();
    $collector = new ElementCollector();

    $collector->start('Claude');
    $entry = elementCollectorEntry($section);
    $items = $collector->stop();

    expect($items)->toHaveCount(1)
        ->and($items[0])->toBe([
            'elementId' => $entry->id,
            'canonicalId' => $entry->id,
            'draftId' => null,
            'ownerId' => null,
            'siteId' => $entry->siteId,
            'type' => Entry::class,
            'action' => 'saved',
            'revisionId' => elementCollectorRefetch($entry)->getCurrentRevision()->id,
        ]);
});

it('records the site the save targeted', function() {
    ['section' => $section, 'secondSite' => $secondSite] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $secondSiteEntry = Entry::find()->id($entry->id)->siteId($secondSite->id)->one();
    $collector = new ElementCollector();

    $collector->start('Claude');
    $secondSiteEntry->title = 'Pagina';
    Craft::$app->getElements()->saveElement($secondSiteEntry);
    $items = $collector->stop();

    expect($items)->toHaveCount(1)
        ->and($items[0]['siteId'])->toBe($secondSite->id);
});

it('records a draft save with draftId and canonicalId', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $collector = new ElementCollector();

    $collector->start('Claude');
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    $items = $collector->stop();

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'elementId' => $draft->id,
            'canonicalId' => $entry->id,
            'draftId' => $draft->draftId,
            'action' => 'saved',
            'revisionId' => null,
        ]);
});

it('links the new revision when an outdated draft is applied', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    elementCollectorAgeRevisions($entry);
    // A draft older than its entry's last change, so applying it first merges the entry's changes.
    Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-2 hours'))], ['id' => $draft->id]);
    // applyDraft() checks the dateCreated of the object it is given, so it gets the backdated one.
    $draft = Entry::find()->drafts()->id($draft->id)->status(null)->one();
    expect(ElementHelper::isOutdated($draft))->toBeTrue();
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getDrafts()->applyDraft($draft);
    $items = $collector->stop();

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'elementId' => $entry->id,
            'canonicalId' => $entry->id,
            'draftId' => null,
            'action' => 'saved',
            'revisionId' => elementCollectorRefetch($entry)->getCurrentRevision()->id,
        ]);
});

it('records a nested entry with its ownerId', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $collector = new ElementCollector();

    $collector->start('Claude');
    $entry->setFieldValue('ecBlocks', [
        'entries' => ['new1' => ['type' => 'ecBlock', 'title' => 'Block', 'enabled' => true]],
        'sortOrder' => ['new1'],
    ]);
    Craft::$app->getElements()->saveElement($entry);
    $items = $collector->stop();

    $nested = Entry::find()->ownerId($entry->id)->field('ecBlocks')->status(null)->one();
    expect($nested)->not->toBeNull()
        ->and(array_column($items, 'elementId'))->toEqualCanonicalizing([$entry->id, $nested->id])
        ->and(array_values(array_filter($items, fn(array $item) => $item['elementId'] === $nested->id))[0])
        ->toMatchArray([
            'canonicalId' => $nested->id,
            'ownerId' => $entry->id,
            'action' => 'saved',
        ]);
});

it('records no deletion for the nested entries of an applied draft', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->setFieldValue('ecBlocks', [
        'entries' => ['new1' => ['type' => 'ecBlock', 'title' => 'Block', 'enabled' => true]],
        'sortOrder' => ['new1'],
    ]);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue();
    expect(Entry::find()->ownerId($draft->id)->field('ecBlocks')->status(null)->ids())->toHaveCount(1);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getDrafts()->applyDraft($draft);
    $items = $collector->stop();

    expect(Entry::find()->ownerId($entry->id)->field('ecBlocks')->status(null)->ids())->toHaveCount(1)
        ->and(array_column($items, 'action'))->not->toContain('deleted');
});

it('records no deletion for entries nested below the blocks of an applied draft', function() {
    ['section' => $section] = elementCollectorContent();
    $entries = Craft::$app->getEntries();
    $innerType = new EntryType(['name' => 'EC inner', 'handle' => 'ecInner']);
    expect($entries->saveEntryType($innerType))->toBeTrue();
    $inner = new Matrix(['name' => 'EC inner blocks', 'handle' => 'ecInnerBlocks']);
    $inner->setEntryTypes([$innerType]);
    expect(Craft::$app->getFields()->saveField($inner))->toBeTrue();
    $blockType = $entries->getEntryTypeByHandle('ecBlock');
    $layout = new FieldLayout(['type' => Entry::class]);
    $layout->setTabs([new FieldLayoutTab([
        'name' => 'Content',
        'layout' => $layout,
        'elements' => [new CustomField($inner)],
    ])]);
    $blockType->setFieldLayout($layout);
    expect($entries->saveEntryType($blockType))->toBeTrue();

    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->setFieldValue('ecBlocks', [
        'entries' => ['new1' => [
            'type' => 'ecBlock',
            'title' => 'Block',
            'enabled' => true,
            'fields' => ['ecInnerBlocks' => [
                'entries' => ['new1' => ['type' => 'ecInner', 'title' => 'Inner', 'enabled' => true]],
                'sortOrder' => ['new1'],
            ]],
        ]],
        'sortOrder' => ['new1'],
    ]);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue();
    $draftBlockId = Entry::find()->ownerId($draft->id)->field('ecBlocks')->status(null)->ids()[0];
    expect(Entry::find()->ownerId($draftBlockId)->field('ecInnerBlocks')->status(null)->ids())->toHaveCount(1);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getDrafts()->applyDraft($draft);
    $items = $collector->stop();

    expect(array_column($items, 'action'))->not->toContain('deleted');
});

it('records deleted and restored entries', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getElements()->deleteElement($entry);
    Craft::$app->getElements()->restoreElement($entry);
    $items = $collector->stop();

    expect(array_map(fn(array $item) => [$item['elementId'], $item['action']], $items))
        ->toBe([[$entry->id, 'deleted'], [$entry->id, 'restored']]);
});

it('sets the revision note when it is empty', function(?string $label, string $note) {
    ['section' => $section] = elementCollectorContent();
    $collector = new ElementCollector();

    $collector->start($label);
    $entry = elementCollectorEntry($section);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)->toBe($note);
})->with([
    'with a client label' => ['Claude', 'Via MCP (Claude)'],
    'without a client label' => [null, 'Via MCP'],
]);

it('keeps revision notes that were already set', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();

    $collector->start('Claude');
    $entry->title = 'Fixed';
    $entry->setRevisionNotes('Fixed a typo');
    Craft::$app->getElements()->saveElement($entry);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)->toBe('Fixed a typo');
});

it('marks the note Craft generates when applying a draft without notes', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getDrafts()->applyDraft($draft);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)
        ->toBe('Applied “Draft 1” · Via MCP (Claude)');
});

it('keeps the notes of an applied draft', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    // Notes that read like Craft's generated text still belong to the draft.
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1, null, 'Applied “Draft 1”');
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getDrafts()->applyDraft($draft);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)->toBe('Applied “Draft 1”');
});

it('marks only the note of the apply that generated it', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();

    $collector->start('Claude');
    Craft::$app->getDrafts()->applyDraft($draft);
    elementCollectorAgeRevisions($entry);
    // A later save of the same entry whose own note reads like the first apply's generated text.
    $entry = elementCollectorRefetch($entry);
    $entry->title = 'Fixed';
    $entry->setRevisionNotes('Applied “Draft 1”');
    Craft::$app->getElements()->saveElement($entry);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)->toBe('Applied “Draft 1”');
});

it('does not mark a later note after an apply that failed', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();
    $fail = function() {
        throw new RuntimeException('Apply refused');
    };

    $collector->start('Claude');
    // Registered after the collector's own handler, so the apply fails once its note is expected.
    Craft::$app->getDrafts()->on(Drafts::EVENT_BEFORE_APPLY_DRAFT, $fail);
    try {
        expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(RuntimeException::class, 'Apply refused');
    } finally {
        Craft::$app->getDrafts()->off(Drafts::EVENT_BEFORE_APPLY_DRAFT, $fail);
    }
    $entry = elementCollectorRefetch($entry);
    $entry->title = 'Fixed';
    $entry->setRevisionNotes('Applied “Draft 1”');
    Craft::$app->getElements()->saveElement($entry);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)->toBe('Applied “Draft 1”');
});

it('does not mark the same draft updating its canonical entry after an apply that failed', function() {
    ['section' => $section] = elementCollectorContent();
    $entry = elementCollectorEntry($section);
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->title = 'Changed in draft';
    Craft::$app->getElements()->saveElement($draft);
    elementCollectorAgeRevisions($entry);
    $collector = new ElementCollector();
    $fail = function() {
        throw new RuntimeException('Apply refused');
    };

    $collector->start('Claude');
    Craft::$app->getDrafts()->on(Drafts::EVENT_BEFORE_APPLY_DRAFT, $fail);
    try {
        expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))->toThrow(RuntimeException::class, 'Apply refused');
    } finally {
        Craft::$app->getDrafts()->off(Drafts::EVENT_BEFORE_APPLY_DRAFT, $fail);
    }
    // Saves the canonical entry as a duplicate of the same draft object, as the apply would have.
    Craft::$app->getElements()->updateCanonicalElement($draft, ['revisionNotes' => 'Applied “Draft 1”']);
    $collector->stop();

    expect(elementCollectorRefetch($entry)->getCurrentRevision()->revisionNotes)->toBe('Applied “Draft 1”');
});

it('marks the notes of a draft applied while applying another', function() {
    ['section' => $section] = elementCollectorContent();
    $outerEntry = elementCollectorEntry($section, 'Outer');
    $innerEntry = elementCollectorEntry($section, 'Inner');
    $outerDraft = Craft::$app->getDrafts()->createDraft($outerEntry, 1);
    $outerDraft->title = 'Outer changed';
    Craft::$app->getElements()->saveElement($outerDraft);
    $innerDraft = Craft::$app->getDrafts()->createDraft($innerEntry, 1);
    $innerDraft->title = 'Inner changed';
    Craft::$app->getElements()->saveElement($innerDraft);
    elementCollectorAgeRevisions($outerEntry);
    elementCollectorAgeRevisions($innerEntry);
    $collector = new ElementCollector();
    $applied = false;
    // A save hook that applies another entry's draft before the outer revision is created.
    $applyInner = function(ElementEvent $event) use ($outerDraft, $innerDraft, &$applied) {
        if (!$applied && $event->element->duplicateOf === $outerDraft) {
            $applied = true;
            Craft::$app->getDrafts()->applyDraft($innerDraft);
        }
    };

    $collector->start('Claude');
    Craft::$app->getElements()->on(Elements::EVENT_BEFORE_SAVE_ELEMENT, $applyInner);
    try {
        Craft::$app->getDrafts()->applyDraft($outerDraft);
    } finally {
        Craft::$app->getElements()->off(Elements::EVENT_BEFORE_SAVE_ELEMENT, $applyInner);
    }
    $collector->stop();

    expect($applied)->toBeTrue()
        ->and(elementCollectorRefetch($innerEntry)->getCurrentRevision()->revisionNotes)
        ->toBe('Applied “Draft 1” · Via MCP (Claude)')
        ->and(elementCollectorRefetch($outerEntry)->getCurrentRevision()->revisionNotes)
        ->toBe('Applied “Draft 1” · Via MCP (Claude)');
});
