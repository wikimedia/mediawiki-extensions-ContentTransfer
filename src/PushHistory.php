<?php

namespace ContentTransfer;

use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

class PushHistory {

	/**
	 * @param Title $title
	 * @param User $user
	 * @param string $target
	 * @param ILoadBalancer $lb
	 * @param RevisionLookup $revisionLookup
	 * @param ActorNormalization $actorNormalization
	 */
	public function __construct(
		private readonly Title $title,
		private readonly User $user,
		private readonly string $target,
		private readonly ILoadBalancer $lb,
		private readonly RevisionLookup $revisionLookup,
		private readonly ActorNormalization $actorNormalization
	) {
	}

	/**
	 * Insert tracking
	 */
	public function insert() {
		if ( $this->getLastPush() ) {
			$this->doUpdate();
		} else {
			$this->doInsert();
		}
	}

	/**
	 * Is page changed since the last time it was pushed
	 *
	 * @return bool
	 */
	public function isChangedSinceLastPush() {
		$lastPush = $this->getLastPush();
		if ( !$lastPush ) {
			// Never been pushed before
			return true;
		}

		$revision = $this->revisionLookup->getRevisionByTitle( $this->title );
		if (
			$revision &&
			$revision->getTimestamp() &&
			$revision->getTimestamp() > $lastPush->ph_timestamp
		) {
			return true;
		}

		return false;
	}

	/**
	 * @return \stdClass|false
	 */
	protected function getLastPush() {
		return $this->lb->getConnection( DB_REPLICA )->newSelectQueryBuilder()
			->from( 'push_history' )
			->select( [ '*' ] )
			->where( [
				'ph_page' => $this->title->getArticleID(),
				'ph_target' => $this->target
			] )
			->caller( __METHOD__ )
			->fetchRow();
	}

	/**
	 * @return bool
	 */
	protected function doUpdate(): bool {
		$dbw = $this->lb->getConnection( DB_PRIMARY );
		$dbw->newUpdateQueryBuilder()
			->update( 'push_history' )
			->set( [
				'ph_user' => $this->user->getId(),
				'ph_actor' => $this->getActorId( $dbw ),
				'ph_timestamp' => wfTimestamp( TS_MW )
			] )
			->where( [
				'ph_page' => $this->title->getArticleID(),
				'ph_target' => $this->target
			] )
			->caller( __METHOD__ )
			->execute();
		return true;
	}

	/**
	 * @return true
	 */
	protected function doInsert() {
		$dbw = $this->lb->getConnection( DB_PRIMARY );
		$dbw->newInsertQueryBuilder()
			->insertInto( 'push_history' )
			->row( [
				'ph_page' => $this->title->getArticleID(),
				'ph_user' => $this->user->getId(),
				'ph_actor' => $this->getActorId( $dbw ),
				'ph_target' => $this->target,
				'ph_timestamp' => wfTimestamp( TS_MW )

			] )
			->caller( __METHOD__ )
			->execute();
		return true;
	}

	/**
	 * @param IDatabase $dbw
	 * @return int
	 */
	private function getActorId( IDatabase $dbw ): int {
		return $this->user->isRegistered() ? $this->actorNormalization->acquireActorId( $this->user, $dbw ) : 0;
	}
}
