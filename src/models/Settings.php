<?php

namespace lameco\mcpactivity\models;

use craft\base\Model;

/**
 * Plugin settings, overridable in `config/mcp-activity.php`.
 */
class Settings extends Model
{
    /**
     * Whether read-only calls (`resources/read`, `prompts/get` and read-only tools) are logged.
     */
    public bool $logReads = true;

    /**
     * Days a logged call is kept; `0` keeps calls forever.
     */
    public int $retentionDays = 90;

    protected function defineRules(): array
    {
        return [
            [['logReads'], 'boolean'],
            [['retentionDays'], 'integer', 'min' => 0],
        ];
    }
}
