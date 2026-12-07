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
	 * approved afterwards: ApprovedRevs replaces its links updates. (Created
	 * by that user rather than edited over an approved revision: such an edit
	 * runs ApprovedRevs::doPageUpdates(), which fails under MediaWiki 1.45.)
	 */
	private function approvedPageByNonApprover( string $name, string $text ): Title {
		$sysop = $this->getTestSysop()->getUser();
		$title = Title::makeTitle( NS_MAIN, $name );
		$editor = $this->getMutableTestUser( [ 'experienced-editor' ] )->getUser();
		$this->assertFalse( ApprovedRevs::userCanApprove( $editor, $title ) );
		$status = $this->editPage( $title, $text, 'Création', NS_MAIN, $editor );
		$this->assertStatusGood( $status );
		ApprovedRevs::setApprovedRevID( $title, $status->getNewRevision()->getId(), $sysop, true );
		// The links were stored from the blank content of an unapproved page:
		// refresh them from the approved revision.
		$this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )
			->doSecondaryDataUpdates( [ 'recursive' => false ] );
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

	/** @return string[] */
	private function values( Title $page ): array {
		$values = StoreFactory::getStore()->getPropertyValues(
			DIWikiPage::newFromTitle( $page ),
			DIProperty::newFromUserLabel( 'ARProbeProperty' )
		);
		return array_map( static fn ( $value ) => $value->getDBkey(), array_values( $values ) );
	}
}
