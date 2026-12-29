<?php

namespace PageImages;

use Exception;
use MediaWiki\Config\Config;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\DB\VirtualDomains;
use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Linker\LinksMigration;
use MediaWiki\MainConfigNames;
use MediaWiki\Media\FormatMetadata;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\TitleFactory;
use RuntimeException;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\Ext\DOMDataUtils;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\Parsoid\Ext\WTUtils;
use Wikimedia\Parsoid\Utils\Utils;
use Wikimedia\Rdbms\ILBFactory;

/**
 * Logic to collect, score and select page image candidates.
 *
 * @license WTFPL
 * @author Max Semenik
 * @author Thiemo Kreuz
 */
class PageImageCandidateProcessor {

	public function __construct(
		protected Config $config,
		private readonly RepoGroup $repoGroup,
		private readonly WANObjectCache $mainWANObjectCache,
		private readonly HttpRequestFactory $httpRequestFactory,
		private readonly ILBFactory $lbFactory,
		private readonly TitleFactory $titleFactory,
		private readonly LinksMigration $linksMigration,
	) {
	}

	/**
	 * Find the best images out of an array of candidates
	 *
	 * @param PageImageCandidate[] $images
	 * @return array{string|false,string|false} The best image, and the best free image
	 */
	public function findBestImages( array $images ) {
		if ( !$images ) {
			return [ false, false ];
		}

		$scores = $this->scoreByFileName( $images );

		$bestImageName = false;
		$freeImageName = false;

		foreach ( $scores as $name => $score ) {
			if ( $score > 0 ) {
				if ( !$bestImageName || $score > $scores[$bestImageName] ) {
					$bestImageName = $name;
				}
				if ( ( !$freeImageName || $score > $scores[$freeImageName] ) && $this->isImageFree( $name ) ) {
					$freeImageName = $name;
				}
			}
		}
		return [ $bestImageName, $freeImageName ];
	}

	/**
	 * Rank candidates by score, best first.
	 *
	 * Does not filter out images by copyright status.
	 *
	 * @since 1.48
	 * @param PageImageCandidate[] $images
	 * @return string[] File names, best first. Images scoring zero or less are
	 *  omitted, since a non-positive score means the image is unsuitable rather than
	 *  merely weak. A file used more than once keeps its best score and appears once.
	 */
	public function rankImages( array $images ): array {
		$scores = array_filter(
			$this->scoreByFileName( $images ),
			static fn ( $score ) => $score > 0
		);
		arsort( $scores, SORT_NUMERIC );

		return array_keys( $scores );
	}

	/**
	 * Score every candidate, keyed by file name.
	 *
	 * A file used more than once on a page keeps its best score, since the same image
	 * can appear both as a small icon and as a full-size illustration.
	 *
	 * @param PageImageCandidate[] $images
	 * @return float[] Scores keyed by file name, in the order the images were given
	 */
	private function scoreByFileName( array $images ): array {
		$scores = [];
		$position = 0;

		foreach ( $images as $image ) {
			$score = $this->getScore( $image, $position++ );
			$fileName = $image->getFileName();
			$scores[$fileName] = max( $scores[$fileName] ?? -1, $score );
		}

		return $scores;
	}

	/**
	 * Returns true if only images in the lead section should be candidates
	 */
	public function isLeadSectionOnly(): bool {
		return (bool)$this->config->get( 'PageImagesLeadSectionOnly' );
	}

	/**
	 * Returns true if data for pages in this namespace should be saved
	 */
	public function inProcessedNamespace( int $namespace ): bool {
		static $flipped = null;
		$flipped ??= array_flip( $this->config->get( 'PageImagesNamespaces' ) );

		return isset( $flipped[$namespace] );
	}

	/**
	 * Estimates image size as displayed if not explicitly provided. We don't follow the core size
	 * calculation algorithm precisely because it's not required and editor's intentions are more
	 * important than the precise number.
	 */
	public function calcWidth( array &$params, int $fileWidth, int $fileHeight ): void {
		if ( isset( $params['handler']['width'] ) ) {
			return;
		}

		$height = $params['handler']['height'] ?? null;
		if ( $height !== null && $fileHeight > 0 ) {
			$params['handler']['width'] = $fileWidth * ( $height / $fileHeight );
		} elseif ( isset( $params['frame']['thumbnail'] )
			|| isset( $params['frame']['thumb'] )
			|| isset( $params['frame']['frameless'] )
		) {
			$thumbLimits = $this->config->get( MainConfigNames::ThumbLimits );
			$defaultUserOptions = $this->config->get( MainConfigNames::DefaultUserOptions );
			$params['handler']['width'] = $thumbLimits[$defaultUserOptions['thumbsize']]
				?? 250;
		} else {
			$params['handler']['width'] = $fileWidth;
		}
	}

	/**
	 * Return score for image, the more the better, if it is less than zero,
	 * the image shouldn't be used for anything
	 *
	 * @param PageImageCandidate $image Associative array describing an image
	 * @param int $position Image order on page
	 * @return float
	 */
	protected function getScore( PageImageCandidate $image, int $position ) {
		$classes = preg_split( '/\s+/', $image->getFrameClass(), -1, PREG_SPLIT_NO_EMPTY );
		// Exclude images with class="notpageimage"
		if ( in_array( 'notpageimage', $classes ) ) {
			return -1000;
		}

		$pageImagesScores = $this->config->get( 'PageImagesScores' );
		if ( $image->getHandlerWidth() ) {
			// Standalone image
			$score = $this->scoreFromTable( $image->getHandlerWidth(), $pageImagesScores['width'] );
		} else {
			// From gallery
			$score = $this->scoreFromTable( $image->getFullWidth(), $pageImagesScores['galleryImageWidth'] );
		}

		if ( isset( $pageImagesScores['position'][$position] ) ) {
			$score += $pageImagesScores['position'][$position];
		}

		$ratio = intval( $this->getRatio( $image ) * 10 );
		$score += $this->scoreFromTable( $ratio, $pageImagesScores['ratio'] );

		// T91683: Prefer images with class="pageimage". We're simply adding to the current score rather than returning
		// earlier, so that the algorithm still helps decide which image to use when multiple have this class.
		if ( in_array( 'pageimage', $classes ) ) {
			$score += 1000;
		}

		$denylist = $this->getDenylist();
		if ( isset( $denylist[$image->getFileName()] ) ) {
			$score = -1000;
		}

		return $score;
	}

	/**
	 * Return score based on table of ranges
	 *
	 * @param int $value The number that the various bounds are compared against
	 * to calculate the score
	 * @param float[] $scores Table of scores for different ranges of $value
	 * @return float
	 */
	protected function scoreFromTable( int $value, array $scores ) {
		$lastScore = 0;

		// The loop stops at the *first* match, and therefore *requires* the input array keys to be
		// in increasing order.
		ksort( $scores, SORT_NUMERIC );
		foreach ( $scores as $upperBoundary => $score ) {
			$lastScore = $score;

			if ( $value <= $upperBoundary ) {
				break;
			}
		}

		if ( !is_numeric( $lastScore ) ) {
			wfLogWarning( 'The PageImagesScores setting must only contain numeric values!' );
		}

		return (float)$lastScore;
	}

	/**
	 * Check whether image's copyright allows it to be used freely.
	 *
	 * @param string $fileName Name of the image file
	 * @return bool
	 */
	protected function isImageFree( string $fileName ): bool {
		$file = $this->repoGroup->findFile( $fileName );
		if ( $file ) {
			// Process copyright metadata from CommonsMetadata, if present.
			// Image is considered free if the value is '0' or unset.
			return empty( $this->fetchFileMetadata( $file )['NonFree']['value'] );
		}
		return true;
	}

	/**
	 * Fetch file metadata
	 *
	 * @param File $file File to fetch metadata from
	 * @return array
	 */
	protected function fetchFileMetadata( File $file ): array {
		$format = new FormatMetadata;
		$context = new DerivativeContext( $format->getContext() );
		// we don't care about the language, and specifying singleLanguage is slightly faster
		$format->setSingleLanguage( true );
		// we don't care about the language, so avoid splitting the cache by selecting English
		$context->setLanguage( 'en' );
		$format->setContext( $context );
		return $format->fetchExtendedMetadata( $file );
	}

	/**
	 * Return width/height ratio of an image as displayed or 0 if not available
	 *
	 * @param PageImageCandidate $image
	 * @return float|int
	 */
	protected function getRatio( PageImageCandidate $image ) {
		$width = $image->getFullWidth();
		$height = $image->getFullHeight();
		return $width > 0 && $height > 0 ? $width / $height : 0;
	}

	/**
	 * Return a list of images denylisted from influencing this extension's output
	 *
	 * @return array<string,int> Flipped associative array in format "image BDB key" => int
	 * @throws Exception
	 */
	protected function getDenylist(): array {
		$callback = function () {
			$list = [];
			foreach ( $this->config->get( 'PageImagesDenylist' ) as $source ) {
				array_push( $list, ...match ( $source['type'] ) {
					'db' => $this->getDbDenylist( $source['db'], $source['page'] ),
					'url' => $this->getUrlDenylist( $source['url'] ),
					default => throw new RuntimeException(
						"unrecognized image denylist type '{$source['type']}'"
					)
				} );
			}

			return array_flip( $list );
		};

		return $this->mainWANObjectCache->buildGetWithSetCallback()
			->key( 'pageimages-denylist' )
			->lifetime( $this->config->get( 'PageImagesDenylistExpiry' ) )
			->callback( $callback )
			->fetch();
	}

	/**
	 * Return list of images linked by the given denylist page
	 *
	 * @param string|false $dbName Database name or false for current database
	 * @param string $page
	 * @return string[]
	 */
	private function getDbDenylist( $dbName, string $page ): array {
		$title = $this->titleFactory->newFromText( $page );
		if ( !$title || !$title->canExist() ) {
			return [];
		}

		$dbr = $this->lbFactory->getRemoteReplicaDatabase( $dbName, VirtualDomains::LINKS );
		$id = $dbr->newSelectQueryBuilder()
			->select( 'page_id' )
			->from( 'page' )
			->where( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )->fetchField();
		if ( !$id ) {
			return [];
		}
		[ $blNamespace, $blTitle ] = $this->linksMigration->getTitleFields( 'pagelinks' );
		$queryInfo = $this->linksMigration->getQueryInfo( 'pagelinks' );

		return $dbr->newSelectQueryBuilder()
			->select( $blTitle )
			->tables( $queryInfo['tables'] )
			->joinConds( $queryInfo['joins'] )
			->where( [ 'pl_from' => (int)$id, $blNamespace => NS_FILE ] )
			->caller( __METHOD__ )->fetchFieldValues();
	}

	/**
	 * Return list of images on given remote denylist page.
	 *
	 * Not quite 100% bulletproof due to localised namespaces and so on.
	 * Though if you beat people if they add bad entries to the list... :)
	 *
	 * @param string $url
	 * @return string[]
	 */
	private function getUrlDenylist( string $url ): array {
		$list = [];
		$text = $this->httpRequestFactory->get( $url, [ 'timeout' => 3 ], __METHOD__ );
		$fileExtensions = $this->config->get( MainConfigNames::FileExtensions );
		$regex = '/\[\[:([^|\#]*?\.(?:' . implode( '|', $fileExtensions ) . '))/i';

		if ( $text && preg_match_all( $regex, $text, $matches ) ) {
			foreach ( $matches[1] as $s ) {
				$t = $this->titleFactory->makeTitleSafe( NS_FILE, $s );

				if ( $t ) {
					$list[] = $t->getDBkey();
				}
			}
		}

		return $list;
	}

	/**
	 * @return array an array keyed by 'candidates' and 'candidatesInLead' (if asked for and available)
	 *
	 * @since 1.48
	 */
	public function fetchImageCandidates( ParserOutput $parserOutput, bool $needsLead = false ): array {
		$candidates = $parserOutput->getExtensionData( 'pageImages' );
		if ( !$parserOutput->getContentHolder()->isParsoidContent() || ( !$needsLead && $candidates !== null ) ) {
			return [ 'candidates' => array_map( PageImageCandidate::newFromArray( ... ), $candidates ?? [] ) ];
		}

		$root = $parserOutput->getContentHolder()->getAsDom();
		if ( $root === null ) {
			return [ 'candidates' => [] ];
		}
		return $this->getImageCandidatesFromDom( $root );
	}

	/**
	 * Find the media elements in document order.
	 * @return list<array{Element,bool}> The media elements, and whether they are in the lead section
	 */
	private function findMediaElements( DocumentFragment|Element $root ): array {
		$mediaElements = [];
		$inLeadSection = true;
		$this->collectMediaElements( $root, $mediaElements, $inLeadSection );
		return $mediaElements;
	}

	private function collectMediaElements(
		DocumentFragment|Element $node, array &$mediaElements, bool &$inLeadSection
	): void {
		// I'd prefer to have a 'h1, h2, h3, h4, h5, h6, [typeof*="mw:File"]' Zest selector rather than the
		// traversal. BUT: ordering nodes in DOM (via DOMNode::compareDocumentPosition) only comes in PHP 8.4,
		// which breaks the ordering with a multiple selector, so let's do the traversal ourselves instead.
		for ( $child = $node->firstChild; $child; $child = $child->nextSibling ) {
			if ( !$child instanceof Element ) {
				continue;
			}
			if ( str_contains( DOMCompat::getAttribute( $child, 'typeof' ) ?? '', 'mw:File' ) &&
				!$this->isMissingFile( $child )
			) {
				$mediaElements[] = [ $child, $inLeadSection ];
			}
			$this->collectMediaElements( $child, $mediaElements, $inLeadSection );
			// In the legacy parser, the lead section ends at the first wikitext heading, detected by the section edit
			// link; if an image belongs to this heading, it is considered a part of the lead section.
			// This does look like a corner case, but let's implement it here as well - especially since there's a
			// test explicitly for that (PageImages with toc and image in heading), which probably checks more for the
			// absence of the comment in the TOC than for the fact that the image is part of the lead.
			if ( preg_match( '/^h[1-6]$/', DOMUtils::nodeName( $child ) ) &&
				!WTUtils::isLiteralHTMLNode( $child )
			) {
				$inLeadSection = false;
			}
		}
	}

	/**
	 * Get the classes from the class= option, like the legacy parser. Remove the classes that
	 * Parsoid adds to the wrapper for the size, border and alignment options.
	 */
	private function getEditorClasses( Element $element ): string {
		$classes = preg_split( '/\s+/', DOMCompat::getAttribute( $element, 'class' ) ?? '', -1, PREG_SPLIT_NO_EMPTY );
		return implode( ' ', preg_grep(
			'/^mw-(?:default-size|image-border|halign-.+|valign-.+)$/', $classes, PREG_GREP_INVERT
		) );
	}

	private function isInGallery( Element $element ): bool {
		for ( $node = $element->parentNode; $node instanceof Element; $node = $node->parentNode ) {
			if ( DOMUtils::hasTypeOf( $node, 'mw:Extension/gallery' ) ) {
				return true;
			}
		}
		return false;
	}

	private function isMissingFile( Element $element ): bool {
		if ( !DOMUtils::hasTypeOf( $element, 'mw:Error' ) ) {
			return false;
		}
		foreach ( DOMDataUtils::getDataMw( $element )->errors ?? [] as $error ) {
			if ( $error->key === 'apierror-filedoesnotexist' ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Make a page image candidate from a media element, with the same parameters as the legacy parser.
	 */
	private function makeCandidate( Element $element ): ?PageImageCandidate {
		$fileElement = DOMCompat::querySelector( $element, '.mw-file-element' );
		if ( !$fileElement ) {
			return null;
		}
		// Other extensions (e.g. Kartographer) can make media elements that are not files
		$resource = DOMCompat::getAttribute( $fileElement, 'resource' );
		if ( $resource === null ) {
			return null;
		}
		$title = $this->titleFactory->newFromText(
			Utils::decodeURIComponent( preg_replace( '#^\./#', '', $resource ) ),
			NS_FILE
		);
		if ( !$title ) {
			return null;
		}

		$fileWidth = (int)( DOMCompat::getAttribute( $fileElement, 'data-file-width' )
			?: DOMCompat::getAttribute( $fileElement, 'width' ) );
		$fileHeight = (int)( DOMCompat::getAttribute( $fileElement, 'data-file-height' )
			?: DOMCompat::getAttribute( $fileElement, 'height' ) );

		// The legacy parser gives no size and no frame parameters to gallery images
		$params = [];
		if ( !$this->isInGallery( $element ) ) {
			$params['frame']['class'] = $this->getEditorClasses( $element );
			$format = DOMUtils::matchTypeOf( $element, '#^mw:File/(Thumb|Frameless)$#D' );
			if ( $format === 'mw:File/Thumb' ) {
				$params['frame']['thumbnail'] = true;
			} elseif ( $format === 'mw:File/Frameless' ) {
				$params['frame']['frameless'] = true;
			}
			if ( !DOMUtils::hasClass( $element, 'mw-default-size' ) ) {
				// TODO: use the requested size, not the rendered size
				$params['handler']['width'] = (int)$fileElement->getAttribute( 'width' );
			}
		}
		$this->calcWidth( $params, $fileWidth, $fileHeight );
		$params['handler']['width'] = (int)$params['handler']['width'];

		return PageImageCandidate::newFromArray( [
			'filename' => $title->getDBkey(),
			'fullwidth' => $fileWidth,
			'fullheight' => $fileHeight,
		] + $params );
	}

	/**
	 * @return array<string,array<PageImageCandidate>> keyed by "candidates" and "candidatesInLead"
	 *
	 * @internal
	 */
	public function getImageCandidatesFromDom( DocumentFragment|Element $root ): array {
		$candidates = [];
		$candidatesInLead = [];
		foreach ( $this->findMediaElements( $root ) as [ $element, $inLeadSection ] ) {
			$candidate = $this->makeCandidate( $element );
			if ( $candidate ) {
				$candidates[] = $candidate;
				if ( $inLeadSection ) {
					$candidatesInLead[] = $candidate;
				}
			}
		}

		return [ "candidates" => $candidates, "candidatesInLead" => $candidatesInLead ];
	}

}
