<?php
require $argv[1] . '/lib/base.php';
$user = \OCP\Server::get(\OCP\IUserManager::class)->get('admin');
\OCP\Server::get(\OCP\IUserSession::class)->setUser($user);
$broker = \OCP\Server::get(\OCP\Talk\IBroker::class);
var_dump($broker->hasBackend(), $broker->isAllowedToCreateConversations(), $broker->isEnabledForUser());
$o = $broker->newConversationOptions()->setPublic();
var_dump(method_exists($o, 'setMeetingDate'));
$now = new DateTimeImmutable();
$o = $o->setMeetingDate($now, $now);
$c = $broker->createConversation("admin's meeting", [$user], $o);
echo "TOKEN=", $c->getId(), "\nURL=", $c->getAbsoluteUrl(), "\n";
