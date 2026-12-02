<?php

namespace lameco\mcpactivity\log;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\events\ElementEvent;
use craft\events\RevisionEvent;
use craft\services\Elements;
use craft\services\Revisions;

/**
 * Collects the elements one MCP request changed, and notes the request on the revisions it creates.
 *
 * Craft fires far more element events than the client asked for: one per site copy, one for each
 * revision, and one for the draft that applying it deletes. Those are folded into one item per
 * element and action.
 */
final class ElementCollector
{
    public const ACTION_SAVED = 'saved';
    public const ACTION_DELETED = 'deleted';
    public const ACTION_RESTORED = 'restored';

    private bool $collecting = false;
    private string $revisionNote = '';

    /**
     * @var array<string, array{elementId:int, canonicalId:int, draftId:?int, ownerId:?int, siteId:?int, type:string, action:string, revisionId:?int}>
     */
    private array $items = [];

    /**
     * A revision is saved inside its canonical element's save, so before that element's item exists.
     *
     * @var array<int, int> revision ID by canonical ID
     */
    private array $revisionIds = [];

    /**
     * @var array<int, true> drafts applied during this request, whose deletion is part of the apply
     */
    private array $appliedDraftIds = [];

    public function start(?string $noteLabel): void
    {
        if ($this->collecting) {
            $this->stop();
        }

        $this->collecting = true;
        $this->revisionNote = $noteLabel === null ? 'Via MCP' : sprintf('Via MCP (%s)', $noteLabel);
        $this->items = [];
        $this->revisionIds = [];
        $this->appliedDraftIds = [];

        // Element::$revisionNotes cannot be read from outside, so the note goes on Craft's own
        // revision event, which carries the notes createRevision() is about to store.
        Craft::$app->getRevisions()->on(Revisions::EVENT_BEFORE_CREATE_REVISION, [$this, 'handleBeforeCreateRevision']);
        $elements = Craft::$app->getElements();
        $elements->on(Elements::EVENT_AFTER_SAVE_ELEMENT, [$this, 'handleAfterSave']);
        $elements->on(Elements::EVENT_AFTER_DELETE_ELEMENT, [$this, 'handleAfterDelete']);
        $elements->on(Elements::EVENT_AFTER_RESTORE_ELEMENT, [$this, 'handleAfterRestore']);
    }

    /**
     * @return list<array{elementId:int, canonicalId:int, draftId:?int, ownerId:?int, siteId:?int, type:string, action:string, revisionId:?int}>
     */
    public function stop(): array
    {
        if (!$this->collecting) {
            return [];
        }

        Craft::$app->getRevisions()->off(Revisions::EVENT_BEFORE_CREATE_REVISION, [$this, 'handleBeforeCreateRevision']);
        $elements = Craft::$app->getElements();
        $elements->off(Elements::EVENT_AFTER_SAVE_ELEMENT, [$this, 'handleAfterSave']);
        $elements->off(Elements::EVENT_AFTER_DELETE_ELEMENT, [$this, 'handleAfterDelete']);
        $elements->off(Elements::EVENT_AFTER_RESTORE_ELEMENT, [$this, 'handleAfterRestore']);
        $this->collecting = false;

        $items = array_values($this->items);
        $this->items = [];
        $this->revisionIds = [];
        $this->appliedDraftIds = [];

        return $items;
    }

    /**
     * @internal
     */
    public function handleBeforeCreateRevision(RevisionEvent $event): void
    {
        if ($event->revisionNotes === null || $event->revisionNotes === '') {
            $event->revisionNotes = $this->revisionNote;
        }
    }

    /**
     * @internal
     */
    public function handleAfterSave(ElementEvent $event): void
    {
        try {
            $element = $event->element;
            if ($element->getIsRevision()) {
                $this->linkRevision($element);
                return;
            }
            // Site copies and the re-save that syncs an outdated draft with its canonical
            // element (which applying it can trigger) are not changes the client made.
            if ($element->propagating || $element->mergingCanonicalChanges) {
                return;
            }

            // Applying a draft saves the canonical element as a duplicate of that draft.
            $source = $element->duplicateOf;
            if ($source !== null && $source->getIsDraft() && $source->getCanonicalId() === $element->id) {
                $this->appliedDraftIds[(int)$source->id] = true;
            }

            $this->record($element, self::ACTION_SAVED);
        } catch (\Throwable $e) {
            Craft::error('Could not collect a saved element: ' . $e->getMessage(), 'mcp-activity');
        }
    }

    /**
     * @internal
     */
    public function handleAfterDelete(ElementEvent $event): void
    {
        try {
            $element = $event->element;
            if ($element->getIsRevision() || isset($this->appliedDraftIds[(int)$element->id])) {
                return;
            }

            $this->record($element, self::ACTION_DELETED);
        } catch (\Throwable $e) {
            Craft::error('Could not collect a deleted element: ' . $e->getMessage(), 'mcp-activity');
        }
    }

    /**
     * @internal
     */
    public function handleAfterRestore(ElementEvent $event): void
    {
        try {
            if ($event->element->getIsRevision()) {
                return;
            }

            $this->record($event->element, self::ACTION_RESTORED);
        } catch (\Throwable $e) {
            Craft::error('Could not collect a restored element: ' . $e->getMessage(), 'mcp-activity');
        }
    }

    private function linkRevision(ElementInterface $revision): void
    {
        $canonicalId = $revision->getCanonicalId();
        if ($canonicalId === null) {
            return;
        }

        $this->revisionIds[$canonicalId] = (int)$revision->id;
        $key = $canonicalId . ':' . self::ACTION_SAVED;
        if (isset($this->items[$key])) {
            $this->items[$key]['revisionId'] = (int)$revision->id;
        }
    }

    private function record(ElementInterface $element, string $action): void
    {
        $elementId = (int)$element->id;
        $key = $elementId . ':' . $action;
        if (isset($this->items[$key])) {
            return;
        }

        $this->items[$key] = [
            'elementId' => $elementId,
            'canonicalId' => (int)($element->getCanonicalId() ?? $elementId),
            'draftId' => $element->draftId,
            'ownerId' => $element instanceof NestedElementInterface ? $element->getOwnerId() : null,
            'siteId' => $element->siteId,
            'type' => $element::class,
            'action' => $action,
            'revisionId' => $action === self::ACTION_SAVED ? ($this->revisionIds[$elementId] ?? null) : null,
        ];
    }
}
