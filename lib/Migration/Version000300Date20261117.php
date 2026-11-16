<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The organizer's display name is no longer copied (GDPR, renames): it is looked up when shown.
 */
class Version000300Date20261117 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('talk_assistant_meetings')) {
			return null;
		}
		$table = $schema->getTable('talk_assistant_meetings');
		if (!$table->hasColumn('organizer_name')) {
			return null;
		}
		$table->dropColumn('organizer_name');
		if (!$table->hasIndex('ta_meetings_organizer')) {
			$table->addIndex(['organizer_uid'], 'ta_meetings_organizer');
		}
		return $schema;
	}
}
