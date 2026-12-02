<?php

namespace lameco\mcpactivity\log;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\events\BulkOpEvent;
use craft\events\DeleteElementEvent;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\events\RevisionEvent;
use craft\services\Drafts;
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
     * Drafts applied during this request, and the entries nested in them at any depth: deleting
     * them is part of the apply, as their copies now belong to the canonical element.
     *
     * @var array<int, true>
     */
    private array $applyDeletionIds = [];

    /**
     * Applies of drafts without notes of their own that are still running, innermost last, each
     * with the note Craft generates for it and the transaction depth its event fired at.
     *
     * Drafts::applyDraft() wraps everything after its before event in a transaction, so while an
     * apply runs every event inside it fires deeper than that depth. An apply that throws fires no
     * after event; once any later event fires at or above its depth, it has ended.
     *
     * @var list<array{draft:ElementInterface, note:string, depth:int}>
     */
    private array $activeApplies = [];

    public function start(?string $noteLabel): void
    {
        if ($this->collecting) {
            $this->stop();
        }

        $this->collecting = true;
        $this->revisionNote = $noteLabel === null ? 'Via MCP' : sprintf('Via MCP (%s)', $noteLabel);
        $this->items = [];
        $this->revisionIds = [];
        $this->applyDeletionIds = [];
        $this->activeApplies = [];

        // Element::$revisionNotes cannot be read from outside, so the note goes on Craft's own
        // revision event, which carries the notes createRevision() is about to store.
        Craft::$app->getRevisions()->on(Revisions::EVENT_BEFORE_CREATE_REVISION, [$this, 'handleBeforeCreateRevision']);
        Craft::$app->getDrafts()->on(Drafts::EVENT_BEFORE_APPLY_DRAFT, [$this, 'handleBeforeApplyDraft']);
        Craft::$app->getDrafts()->on(Drafts::EVENT_AFTER_APPLY_DRAFT, [$this, 'handleAfterApplyDraft']);
        $elements = Craft::$app->getElements();
        $elements->on(Elements::EVENT_BEFORE_BULK_OP, [$this, 'handleBeforeBulkOp']);
        $elements->on(Elements::EVENT_AFTER_SAVE_ELEMENT, [$this, 'handleAfterSave']);
        $elements->on(Elements::EVENT_BEFORE_DELETE_ELEMENT, [$this, 'handleBeforeDelete']);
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
        Craft::$app->getDrafts()->off(Drafts::EVENT_BEFORE_APPLY_DRAFT, [$this, 'handleBeforeApplyDraft']);
        Craft::$app->getDrafts()->off(Drafts::EVENT_AFTER_APPLY_DRAFT, [$this, 'handleAfterApplyDraft']);
        $elements = Craft::$app->getElements();
        $elements->off(Elements::EVENT_BEFORE_BULK_OP, [$this, 'handleBeforeBulkOp']);
        $elements->off(Elements::EVENT_AFTER_SAVE_ELEMENT, [$this, 'handleAfterSave']);
        $elements->off(Elements::EVENT_BEFORE_DELETE_ELEMENT, [$this, 'handleBeforeDelete']);
        $elements->off(Elements::EVENT_AFTER_DELETE_ELEMENT, [$this, 'handleAfterDelete']);
        $elements->off(Elements::EVENT_AFTER_RESTORE_ELEMENT, [$this, 'handleAfterRestore']);
        $this->collecting = false;

        $items = array_values($this->items);
        $this->items = [];
        $this->revisionIds = [];
        $this->applyDeletionIds = [];
        $this->activeApplies = [];

        return $items;
    }

    /**
     * @internal
     */
    public function handleBeforeCreateRevision(RevisionEvent $event): void
    {
        if ($event->revisionNotes === null || $event->revisionNotes === '') {
            $event->revisionNotes = $this->revisionNote;
            return;
        }

        $this->forgetEndedApplies();
        // Applying a draft saves the canonical element as a duplicate of that draft object, and
        // its revision is created inside that save.
        $source = $event->canonical->duplicateOf;
        for ($i = count($this->activeApplies) - 1; $i >= 0; $i--) {
            if ($this->activeApplies[$i]['draft'] !== $source) {
                continue;
            }
            if ($event->revisionNotes === $this->activeApplies[$i]['note']) {
                $event->revisionNotes .= ' · ' . $this->revisionNote;
            }
            // One apply creates one revision of its canonical element.
            array_splice($this->activeApplies, $i, 1);
            return;
        }
    }

    /**
     * Applying a draft always passes notes to its revision, so a draft without notes of its own
     * gets Craft's `Applied “{name}”` text. Only that generated text is marked; the draft is the
     * evidence, since a draft's own notes can read the same.
     *
     * @internal
     */
    public function handleBeforeApplyDraft(DraftEvent $event): void
    {
        try {
            $this->forgetEndedApplies();
            $draft = $event->draft;
            // Applying the same draft object again means its earlier apply has ended.
            $this->activeApplies = array_values(array_filter(
                $this->activeApplies,
                fn(array $apply) => $apply['draft'] !== $draft,
            ));
            // The event carries the draft's own name and notes (its DraftBehavior), which
            // applyDraft() reads too.
            if ($draft === null || $draft->id === $event->canonical->id || ($event->draftNotes ?? '') !== '') {
                return;
            }

            $this->activeApplies[] = [
                // Drafts::applyDraft() passes this same draft object to updateCanonicalElement().
                'draft' => $draft,
                // Same call as Drafts::applyDraft(), so the text matches in the current language.
                'note' => Craft::t('app', 'Applied “{name}”', ['name' => $event->draftName]),
                'depth' => $this->transactionDepth(),
            ];
        } catch (\Throwable $e) {
            Craft::error('Could not note an applied draft: ' . $e->getMessage(), 'mcp-activity');
        }
    }

    /**
     * @internal
     */
    public function handleAfterApplyDraft(DraftEvent $event): void
    {
        $this->activeApplies = array_values(array_filter(
            $this->activeApplies,
            fn(array $apply) => $apply['draft'] !== $event->draft,
        ));
    }

    /**
     * Elements::duplicateElement(), which updateCanonicalElement() calls, starts a bulk operation
     * before its own transaction when none is running, so this fires at its caller's depth.
     *
     * @internal
     */
    public function handleBeforeBulkOp(BulkOpEvent $event): void
    {
        $this->forgetEndedApplies();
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
                $this->applyDeletionIds[(int)$source->id] = true;
            }

            $this->record($element, self::ACTION_SAVED);
        } catch (\Throwable $e) {
            Craft::error('Could not collect a saved element: ' . $e->getMessage(), 'mcp-activity');
        }
    }

    /**
     * Deleting an element deletes its nested entries inside its own deletion, each between its
     * owner's before and after events, so the owner is known here before its children are.
     *
     * @internal
     */
    public function handleBeforeDelete(DeleteElementEvent $event): void
    {
        try {
            $element = $event->element;
            if ($element instanceof NestedElementInterface && isset($this->applyDeletionIds[(int)$element->getPrimaryOwnerId()])) {
                $this->applyDeletionIds[(int)$element->id] = true;
            }
        } catch (\Throwable $e) {
            Craft::error('Could not check a deleted element: ' . $e->getMessage(), 'mcp-activity');
        }
    }

    /**
     * @internal
     */
    public function handleAfterDelete(ElementEvent $event): void
    {
        try {
            $element = $event->element;
            if ($element->getIsRevision() || isset($this->applyDeletionIds[(int)$element->id])) {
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

    private function forgetEndedApplies(): void
    {
        $depth = $this->transactionDepth();
        $this->activeApplies = array_values(array_filter(
            $this->activeApplies,
            fn(array $apply) => $apply['depth'] < $depth,
        ));
    }

    private function transactionDepth(): int
    {
        $transaction = Craft::$app->getDb()->getTransaction();

        return $transaction === null ? 0 : $transaction->level;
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
