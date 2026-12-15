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
 * Public Talk links found in calendar events (Calendar, Talk "Schedule a meeting", links pasted
 * from Thunderbird or a phone…), so guests opening them get the guided path and the date.
 */
class Version000600Date20261215 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('talk_assistant_cal_links')) {
			return null;
		}
		$table = $schema->createTable('talk_assistant_cal_links');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('token', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('calendar_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('object_uri', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
		// Event title and times; null for private/confidential events (never shown to guests)
		$table->addColumn('title', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('starts_at', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('ends_at', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('recurring', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
		$table->setPrimaryKey(['id'], 'ta_cal_links_pk');
		$table->addIndex(['token'], 'ta_cal_links_token');
		$table->addIndex(['calendar_id', 'object_uri'], 'ta_cal_links_object');
		$table->addIndex(['owner_uid'], 'ta_cal_links_owner');
		return $schema;
	}
}
