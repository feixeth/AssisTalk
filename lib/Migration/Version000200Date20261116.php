<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * What guests see before joining: Talk does not give a guest the room name (see docs/handoff-findings.md).
 */
class Version000200Date20261116 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('talk_assistant_meetings')) {
			return null;
		}
		$table = $schema->createTable('talk_assistant_meetings');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('token', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('organizer_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('starts_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('ends_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id'], 'ta_meetings_pk'); // explicit: the default name is too long for NC 32 (30 chars max)
		$table->addUniqueIndex(['token'], 'ta_meetings_token');
		$table->addIndex(['created_at'], 'ta_meetings_created');
		$table->addIndex(['organizer_uid'], 'ta_meetings_organizer');
		return $schema;
	}
}
