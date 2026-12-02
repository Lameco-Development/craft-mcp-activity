<?php

namespace lameco\mcpactivity\migrations;

use craft\db\Migration;
use craft\db\Table;
use lameco\mcpactivity\log\CallRepository;

class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(CallRepository::TABLE, [
            'id' => $this->primaryKey(),
            'requestUid' => $this->uid(),
            'userId' => $this->integer(),
            // Kept so a row still names its user after the user is deleted.
            'userLabel' => $this->string(),
            'oauthClientId' => $this->string(),
            'clientLabel' => $this->string(),
            'clientInfoName' => $this->string(),
            'clientInfoVersion' => $this->string(),
            'sessionId' => $this->string(),
            'method' => $this->string(64)->notNull(),
            'capability' => $this->string(),
            'outcome' => $this->string(16)->notNull(),
            'errorMessage' => $this->text(),
            'arguments' => $this->json(),
            'argumentsHash' => $this->char(64),
            'elements' => $this->json(),
            'durationMs' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, CallRepository::TABLE, ['dateCreated']);
        $this->createIndex(null, CallRepository::TABLE, ['userId']);
        $this->createIndex(null, CallRepository::TABLE, ['oauthClientId']);
        $this->createIndex(null, CallRepository::TABLE, ['capability']);
        $this->createIndex(null, CallRepository::TABLE, ['requestUid']);
        // The app name fallback looks up the session's initialize call by session and user.
        $this->createIndex(null, CallRepository::TABLE, ['sessionId', 'userId']);
        $this->addForeignKey(null, CallRepository::TABLE, ['userId'], Table::USERS, ['id'], 'SET NULL');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(CallRepository::TABLE);

        return true;
    }
}
