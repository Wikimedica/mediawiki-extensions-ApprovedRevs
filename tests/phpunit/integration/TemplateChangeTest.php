<?php

use MediaWiki\JobQueue\Jobs\RefreshLinksJob;
use MediaWiki\Title\Title;
use SMW\DIProperty;
use SMW\DIWikiPage;
use SMW\StoreFactory;

/**
 * A template change reaches the pages that transclude it when ApprovedRevs
 * builds their links update from the approved revision: the update keeps the
 * recursion of the one it replaces.
 *
 * @covers ApprovedRevsHooks::onRevisionDataUpdates
 * @covers ApprovedRevsHooks::getUpdateForTitle
 * @group Database
 */
class TemplateChangeTest extends MediaWikiIntegrationTestCase {

	/**
	 * A page whose latest revision is by someone who cannot approve, and was
	 * approved afterwards: ApprovedRevs replaces its links updates.
	 */
	private function approvedPageByNonApprover( string $name, string $text ): Title {
		$sysop = $this->getTestSysop()->getUser();
		$title = Title::makeTitle( NS_MAIN, $name );
		$this->editPage( $title, $text . "\n\nPremière version.", 'Création', NS_MAIN, $sysop );
		$editor = $this->getMutableTestUser( [ 'experienced-editor' ] )->getUser();
		$this->assertFalse( ApprovedRevs::userCanApprove( $editor, $title ) );
		$status = $this->editPage( $title, $text, 'Modification', NS_MAIN, $editor );
		$this->assertStatusGood( $status );
		ApprovedRevs::setApprovedRevID( $title, $status->getNewRevision()->getId(), $sysop );
		$this->runJobs();
		return $title;
	}

	public function testATemplateChangeReachesTheSemanticDataOfAnApprovedPage() {
		if ( !class_exists( StoreFactory::class ) ) {
			$this->markTestSkipped( 'Semantic MediaWiki is not loaded.' );
		}
		$sysop = $this->getTestSysop()->getUser();
		$template = Title::makeTitle( NS_TEMPLATE, 'ARTemplateChangeProbe' );
		$this->editPage( $template, '[[ARProbeProperty::Avant]]', 'Modèle', NS_TEMPLATE, $sysop );
		$page = $this->approvedPageByNonApprover( 'ARTemplateChangePage', '{{ARTemplateChangeProbe}}' );
		$this->assertSame( [ 'Avant' ], $this->values( $page ) );
		$this->assertSame( 1, $this->getServiceContainer()->getBacklinkCacheFactory()
			->getBacklinkCache( $template )->getNumLinks( 'templatelinks' ), 'the page transcludes the template' );

		// An approver's template edit is approved at once.
		$this->editPage( $template, '[[ARProbeProperty::Après]]', 'Modèle', NS_TEMPLATE, $sysop );
		$this->runJobs();

		$this->assertSame( [ 'Après' ], $this->values( $page ) );
	}

	public function testARefreshAfterATemplateChangeQueuesNoFurtherRefresh() {
		$sysop = $this->getTestSysop()->getUser();
		$page = $this->approvedPageByNonApprover( 'ARTemplateChangeMiddle', 'Contenu' );
		// A page transcluding it: a recursive update of the middle page
		// would queue a refresh of this one.
		$this->editPage( Title::makeTitle( NS_MAIN, 'ARTemplateChangeTop' ), '{{:ARTemplateChangeMiddle}}', 'Inclusion', NS_MAIN, $sysop );
		$this->runJobs();

		// The refresh a template change queues for the page: not recursive.
		$job = new RefreshLinksJob( $page, [] );
		$this->assertTrue( $job->run() );
		$this->runDeferredUpdates();

		$queue = $this->getServiceContainer()->getJobQueueGroup()->get( 'refreshLinks' );
		$this->assertSame( 0, $queue->getSize(), 'no refresh of the pages transcluding it was queued' );
	}

	/**
	 * An edit over an approved revision by someone who cannot approve leaves
	 * the approved revision in place, and recent changes show that one edit
	 * with its own summary: the update ApprovedRevs runs for the approved
	 * revision is not announced as another edit.
	 */
	public function testAnEditOverAnApprovedRevisionIsRecordedOnce() {
		$sysop = $this->getTestSysop()->getUser();
		$title = Title::makeTitle( NS_MAIN, 'ARPendingEdit' );
		$approved = $this->editPage( $title, 'Version approuvée.', 'Création', NS_MAIN, $sysop )
			->getNewRevision()->getId();
		$editor = $this->getMutableTestUser( [ 'experienced-editor' ] )->getUser();

		$status = $this->editPage( $title, 'Version en attente.', 'Proposition', NS_MAIN, $editor );
		$this->assertStatusGood( $status );
		$this->runJobs();

		$this->assertSame( $approved, ApprovedRevs::getApprovedRevID( $title ) );
		$comments = $this->getDb()->newSelectQueryBuilder()
			->select( 'comment_text' )
			->from( 'recentchanges' )
			->join( 'comment', null, 'comment_id = rc_comment_id' )
			->where( [ 'rc_namespace' => NS_MAIN, 'rc_title' => 'ARPendingEdit' ] )
			->orderBy( 'rc_id' )
			->caller( __METHOD__ )->fetchFieldValues();
		$this->assertSame( [ 'Création', 'Proposition' ], $comments );
	}

	/** @return string[] */
	private function values( Title $page ): array {
		$values = StoreFactory::getStore()->getPropertyValues(
			DIWikiPage::newFromTitle( $page ),
			DIProperty::newFromUserLabel( 'ARProbeProperty' )
		);
		return array_map( static fn ( $value ) => $value->getDBkey(), array_values( $values ) );
	}
}
