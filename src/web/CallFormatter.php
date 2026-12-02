<?php

namespace lameco\mcpactivity\web;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\Cp;
use craft\helpers\Html;

/**
 * Renders the parts of a logged call that the activity screens and the entry sidebar share.
 */
class CallFormatter
{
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
     * App names are self-reported: anyone can register an OAuth client under any name, and clients send their own clientInfo.
     */
    public function reportedLabel(?string $name): string
    {
        if ($name === null || $name === '') {
            return '';
        }

        return Craft::t('mcp-activity', '{name} (reported by the app)', ['name' => $name]);
    }

    /**
     * @param array<string, mixed> $call
     */
    public function userHtml(array $call): string
    {
        $user = $call['userId'] !== null ? Craft::$app->getUsers()->getUserById((int)$call['userId']) : null;

        return $user !== null
            ? Cp::elementChipHtml($user, ['hyperlink' => true])
            : Html::encode((string)$call['userLabel']);
    }

    /**
     * A native chip linking to the element while it exists, a plain label once it is gone.
     */
    public function elementHtml(string $type, int $id, ?int $siteId): string
    {
        $isElementType = is_subclass_of($type, ElementInterface::class);
        // Trashed elements can still be restored; Craft's chip shows them without a link.
        $element = $isElementType ? Craft::$app->getElements()->getElementById($id, $type, $siteId, ['trashed' => null]) : null;

        if ($element !== null) {
            return Cp::elementChipHtml($element, ['hyperlink' => true]);
        }

        return Html::encode(Craft::t('mcp-activity', '{type} {id} (no longer exists)', [
            'type' => $isElementType ? $type::displayName() : $type,
            'id' => $id,
        ]));
    }
}
