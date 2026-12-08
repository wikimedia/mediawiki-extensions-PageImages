<?php

namespace PageImages\Parsoid;

use PageImages\Hooks\ParserFileProcessingHookHandlers;
use PageImages\PageImageCandidate;
use PageImages\PageImageCandidateProcessor;
use PageImages\PageImages;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\Ext\DOMProcessor;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;

/**
 * Parsoid support for page_image and page_image_free page properties.
 * @see ParserFileProcessingHookHandlers for the legacy equivalent
 *
 * @license WTFPL
 */
class PageImagesDOMProcessor extends DOMProcessor {

	public function __construct(
		private readonly PageImageCandidateProcessor $candidateProcessor,
	) {
	}

	/** @inheritDoc */
	public function wtPostprocess(
		ParsoidExtensionAPI $extApi,
		DocumentFragment|Element $root,
		array $options
	): void {
		$namespace = $extApi->getPageConfig()->getLinkTarget()->getNamespace();
		if ( !$this->candidateProcessor->inProcessedNamespace( $namespace ) ) {
			return;
		}

		// Like the legacy parser, consider the whole page if there are no section edit links
		$leadSectionOnly = $this->candidateProcessor->isLeadSectionOnly() &&
			!DOMCompat::querySelector( $root, 'meta[property="mw:PageProp/noeditsection"]' );

		$allImages = $this->candidateProcessor->getImageCandidatesFromDom( $root );
		if ( $leadSectionOnly ) {
			$candidates = $allImages[ 'candidatesInLead' ];
		} else {
			$candidates = $allImages[ 'candidates' ];
		}
		$metadata = $extApi->getMetadata();
		if ( $allImages[ 'candidates' ] ) {
			$metadata->setExtensionData(
				'pageImages',
				array_map(
					static fn ( PageImageCandidate $candidate ) => $candidate->jsonSerialize(),
					$allImages[ 'candidates' ]
				)
			);
		}

		[ $bestImageName, $freeImageName ] = $this->candidateProcessor->findBestImages( $candidates );

		if ( $freeImageName ) {
			$metadata->setUnsortedPageProperty( PageImages::PROP_NAME_FREE, $freeImageName );
		}

		// Only store the image if it's not free. Free image (if any) has already been stored above.
		if ( $bestImageName && $bestImageName !== $freeImageName ) {
			$metadata->setUnsortedPageProperty( PageImages::PROP_NAME, $bestImageName );
		}
	}
}
