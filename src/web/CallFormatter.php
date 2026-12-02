<?php

namespace lameco\mcpactivity\web;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\Html;

/**
 * Renders the parts of a logged call that the activity screens and the entry sidebar share.
 */
class CallFormatter
{
    /**
     * The longest unbroken run breakableHtml leaves whole: about the width of the sidebar column, so a word that fits
     * moves to the next line whole instead of splitting.
     */
    private const UNBROKEN_LENGTH = 22;

    /**
     * Characters after which a long run breaks first, as a reader would split a domain, path or handle.
     */
    private const SEPARATORS = ['.', '-', '_', '@', '/'];

    /**
     * Lookups by ID for one render: a screen names the same users and elements in many rows.
     *
     * @var array<int, User|null>
     */
    private array $users = [];

    /**
     * @var array<string, ElementInterface|null>
     */
    private array $elements = [];

    /**
     * The app's name as a row shows it: a personal access token may have no name, and the app's
     * self-reported clientInfo name stands in for it.
     *
     * @param array<string, mixed> $call
     */
    public function appName(array $call): ?string
    {
        return $call['clientLabel'] !== null && $call['clientLabel'] !== '' ? $call['clientLabel'] : $call['clientInfoName'];
    }

    /**
     * @param array<string, mixed> $call
     */
    public function userHtml(array $call): string
    {
        $user = $this->viewableUser($call);

        // A chip shows the user's current name and links to their account, which only users who may view them should see.
        return $user !== null
            ? Cp::elementChipHtml($user, ['hyperlink' => true])
            : Html::encode((string)$call['userLabel']);
    }

    /**
     * The user's current name as a plain link to their account, or the stored label for a viewer who may not view them.
     *
     * @param array<string, mixed> $call
     */
    public function userLinkHtml(array $call): string
    {
        $user = $this->viewableUser($call);
        if ($user === null) {
            return $this->breakableHtml((string)$call['userLabel']);
        }
        $name = $this->breakableHtml($user->getName());
        $url = $user->getCpEditUrl();

        return $url !== null ? Html::a($name, $url) : $name;
    }

    /**
     * The text, encoded, with `<wbr>` break opportunities in its long unbroken runs, as Craft breaks long paths:
     * a narrow column can then wrap a name such as a long username instead of widening past the sidebar.
     */
    public function breakableHtml(string $text): string
    {
        $parts = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return Html::encode($text);
        }

        return implode('', array_map(
            fn(string $part) => implode('<wbr>', array_map(fn(string $segment) => Html::encode($segment), $this->segments($part))),
            $parts,
        ));
    }

    /**
     * The run cut where it may wrap: whole when it is short or whitespace, else after each separator, and every
     * UNBROKEN_LENGTH characters inside any piece still longer than that.
     *
     * @return list<string>
     */
    private function segments(string $run): array
    {
        // Whole grapheme clusters, so a break never separates a letter from its accent.
        preg_match_all('/\X/u', $run, $matches);
        $graphemes = $matches[0];
        // Whitespace already lets the line wrap; a break beside it would only add an empty line.
        if (count($graphemes) <= self::UNBROKEN_LENGTH || preg_match('/^\s+$/u', $run) === 1) {
            return [$run];
        }

        $pieces = [[]];
        foreach ($graphemes as $i => $grapheme) {
            $pieces[array_key_last($pieces)][] = $grapheme;
            $next = $graphemes[$i + 1] ?? null;
            // The ellipsis of a cut name stays with the character before it, never on a line of its own.
            if ($next !== null && $next !== '…' && in_array($grapheme, self::SEPARATORS, true)) {
                $pieces[] = [];
            }
        }

        $segments = [];
        foreach ($pieces as $piece) {
            $chunkStart = count($segments);
            while ($piece !== []) {
                // An ellipsis due to start a chunk joins the chunk before it, and the chunk after it starts past it.
                if (count($segments) > $chunkStart && $piece[0] === '…') {
                    $segments[array_key_last($segments)] .= array_shift($piece);
                    continue;
                }
                $segments[] = implode('', array_splice($piece, 0, self::UNBROKEN_LENGTH));
            }
        }

        return $segments;
    }

    /**
     * @param array<string, mixed> $call
     */
    private function viewableUser(array $call): ?User
    {
        if ($call['userId'] === null) {
            return null;
        }
        $userId = (int)$call['userId'];
        if (!array_key_exists($userId, $this->users)) {
            $this->users[$userId] = Craft::$app->getUsers()->getUserById($userId);
        }
        $user = $this->users[$userId];

        return $user !== null && $this->canView($user) ? $user : null;
    }

    /**
     * A native chip linking to the element while it exists, a plain label once it is gone, and only
     * its type and ID for a viewer who may not view it: its title alone can be confidential.
     */
    public function elementHtml(string $type, int $id, ?int $siteId): string
    {
        $isElementType = is_subclass_of($type, ElementInterface::class);
        // Trashed elements can still be restored; Craft's chip shows them without a link.
        $element = $this->element($type, $id, $siteId);

        if ($element !== null) {
            if (!$this->canView($element)) {
                return Html::encode(Craft::t('mcp-activity', '{type} #{id}', ['type' => $type::displayName(), 'id' => $id]));
            }

            return Cp::elementChipHtml($element, ['hyperlink' => true]);
        }

        return Html::encode(Craft::t('mcp-activity', '{type} {id} (no longer exists)', [
            'type' => $isElementType ? $type::displayName() : $type,
            'id' => $id,
        ]));
    }

    /**
     * A plain link with the given label to the element, or null when the element is gone or trashed, or
     * the viewer may not view it: the label alone would name something the viewer cannot open.
     */
    public function linkHtml(string $type, int $id, ?int $siteId, string $label): ?string
    {
        $element = $this->element($type, $id, $siteId);
        $url = $element !== null && !$element->trashed && $this->canView($element) ? $element->getCpEditUrl() : null;

        return $url !== null ? Html::a(Html::encode($label), $url) : null;
    }

    /**
     * An owner's chip; the item stores only the owner's ID, and a nested entry's owner can be of any element type.
     */
    public function ownerHtml(int $id, ?int $siteId): string
    {
        $type = Craft::$app->getElements()->getElementTypeById($id);
        if ($type === null) {
            return Html::encode(Craft::t('mcp-activity', '{type} {id} (no longer exists)', [
                'type' => Craft::t('app', 'Element'),
                'id' => $id,
            ]));
        }

        return $this->elementHtml($type, $id, $siteId);
    }

    private function element(string $type, int $id, ?int $siteId): ?ElementInterface
    {
        if (!is_subclass_of($type, ElementInterface::class)) {
            return null;
        }
        $key = "$type:$id:$siteId";
        if (!array_key_exists($key, $this->elements)) {
            $this->elements[$key] = Craft::$app->getElements()->getElementById($id, $type, $siteId, ['trashed' => null]);
        }

        return $this->elements[$key];
    }

    private function canView(ElementInterface $element): bool
    {
        $viewer = Craft::$app->getUser()->getIdentity();

        return $viewer !== null && Craft::$app->getElements()->canView($element, $viewer);
    }
}
