<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Talk\IBroker;

/**
 * All Talk-specific server code lives here, plus the small meetings table guests read.
 */
class MeetingService {
	private const TABLE = 'talk_assistant_meetings';

	public function __construct(
		private IBroker $broker,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private IDBConnection $db,
		private IUserManager $userManager,
		private IUserSession $userSession,
		private IAppManager $appManager,
		private IGroupManager $groupManager,
		private IConfig $config,
	) {
	}

	public function isAvailable(): bool {
		return $this->broker->hasBackend();
	}

	/**
	 * Same rules as Talk: "who can use Talk" and "who can create conversations" (admin settings).
	 * IBroker does not check them in createConversation(), so we must.
	 */
	public function canCreate(): bool {
		$user = $this->userSession->getUser();
		if ($user === null || !$this->isAvailable()) {
			return false;
		}
		// NC 34+: Talk answers itself.
		if (method_exists($this->broker, 'isEnabledForUser') && method_exists($this->broker, 'isAllowedToCreateConversations')) {
			return $this->broker->isEnabledForUser() && $this->broker->isAllowedToCreateConversations();
		}
		// Older servers: the same checks, reading Talk's settings the way Talk 19-23 does (OCA\Talk\Config).
		if (!$this->appManager->isEnabledForUser('spreed', $user)) {
			return false;
		}
		$userGroups = $this->groupManager->getUserGroupIds($user);
		foreach (['allowed_groups', 'start_conversations'] as $key) {
			$groups = json_decode($this->config->getAppValue('spreed', $key, '[]'), true);
			if (is_array($groups) && $groups !== [] && array_intersect($groups, $userGroups) === []) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param bool $permanent false: Talk "event" room, deleted after 28 days without activity once it has ended,
	 *                        and Talk refuses to rename it. true: an ordinary public room that stays.
	 * @return array{token: string, url: string, name: string}
	 */
	public function create(IUser $owner, string $title = '', ?\DateTimeImmutable $start = null, ?\DateTimeImmutable $end = null, bool $permanent = false): array {
		$title = trim($title);
		$name = $title !== '' ? mb_substr($title, 0, 200) : $this->l10n->t('%s\'s meeting', [$owner->getDisplayName()]);
		if ($start !== null && ($end === null || $end <= $start)) {
			$end = $start->modify('+1 hour');
		}
		$options = $this->broker->newConversationOptions()->setPublic();
		// Available since NC 32.0.9 / 33.0.3 / 34.0.0; older servers just get a normal public room.
		if (!$permanent && method_exists($options, 'setMeetingDate')) {
			$now = new \DateTimeImmutable();
			$options = $options->setMeetingDate($start ?? $now, $end ?? $now);
		}
		$token = $this->broker->createConversation($name, [$owner], $options)->getId();

		$query = $this->db->getQueryBuilder();
		try {
			$query->insert(self::TABLE)->values([
				'token' => $query->createNamedParameter($token),
				'title' => $query->createNamedParameter($name),
				'organizer_uid' => $query->createNamedParameter($owner->getUID()),
				'starts_at' => $query->createNamedParameter($start?->getTimestamp()),
				'ends_at' => $query->createNamedParameter($end?->getTimestamp()),
				'created_at' => $query->createNamedParameter(time()),
			])->executeStatement();
		} catch (\Throwable $e) {
			// No orphan public room if we could not record it.
			$this->broker->deleteConversation($token);
			throw $e;
		}

		return [
			'token' => $token,
			'url' => $this->urlGenerator->linkToRouteAbsolute('talk_assistant.public.prejoin', ['token' => $token]),
			'name' => $name,
		];
	}

	/**
	 * What a guest may see before joining. Null when the room was not created through this app.
	 * The organizer's name is looked up now (never stored), so a rename or deletion is reflected.
	 *
	 * @return array{title: string, organizer: ?string, start: ?int, end: ?int}|null
	 */
	public function findPublic(string $token): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('title', 'organizer_uid', 'starts_at', 'ends_at')
			->from(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->setMaxResults(1);
		$result = $query->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		return [
			'title' => (string)$row['title'],
			'organizer' => $this->userManager->getDisplayName((string)$row['organizer_uid']),
			'start' => $row['starts_at'] !== null ? (int)$row['starts_at'] : null,
			'end' => $row['ends_at'] !== null ? (int)$row['ends_at'] : null,
		];
	}

	/**
	 * Meetings this user created here, still to come (or without a date and created recently, or permanent).
	 *
	 * @return list<array{token: string, title: string, start: ?int, end: ?int, createdAt: int}>
	 */
	public function listFor(string $uid): array {
		$query = $this->db->getQueryBuilder();
		$query->select('token', 'title', 'starts_at', 'ends_at', 'created_at')
			->from(self::TABLE)
			->where($query->expr()->eq('organizer_uid', $query->createNamedParameter($uid)))
			->orderBy('created_at', 'DESC')
			->setMaxResults(200);
		$result = $query->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[] = [
				'token' => (string)$row['token'],
				'title' => (string)$row['title'],
				'start' => $row['starts_at'] !== null ? (int)$row['starts_at'] : null,
				'end' => $row['ends_at'] !== null ? (int)$row['ends_at'] : null,
				'createdAt' => (int)$row['created_at'],
			];
		}
		$result->closeCursor();
		return $out;
	}

	/** Talk deleted the room (expired, or deleted by a moderator). */
	public function forgetRoom(string $token): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->executeStatement();
	}

	/** The user was deleted: their rows go too (the Talk rooms themselves are Talk's business). */
	public function forgetUser(string $uid): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('organizer_uid', $query->createNamedParameter($uid)))
			->executeStatement();
	}
}
