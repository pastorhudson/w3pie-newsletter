<?php
/**
 * Reads a Word (.docx) file into a simple list of paragraphs and tables.
 *
 * This knows nothing about WordPress. It opens the file's zip, reads the main
 * document, its links, numbering (bullets) and styles, and returns plain PHP
 * arrays that the Converter turns into blocks.
 *
 * Paragraph:
 *   array(
 *     'type'    => 'p',
 *     'style'   => 'Heading1',          // Word style id, '' when none.
 *     'outline' => 0,                   // Heading level 1-6 from the style, 0 when none.
 *     'list'    => array( 'ordered' => false, 'level' => 0 ) or null,
 *     'align'   => 'center',            // '', 'left', 'center', 'right', 'both'.
 *     'runs'    => array( array( 't' => 'Text', 'b' => true, 'i' => false, 'caps' => false, 'sup' => false, 'sub' => false, 'href' => '' ), array( 'br' => true ) ),
 *     'images'  => array( array( 'path' => 'word/media/image1.png', 'alt' => '', 'cx' => 914400, 'cy' => 914400 ) ),
 *     'boxes'   => array( array( ...nodes inside a text box... ) ),
 *   )
 *
 * Table:
 *   array( 'type' => 'table', 'rows' => array( array( 'header' => false, 'cells' => array( array( 'span' => 1, 'merge' => '', 'nodes' => array( ... ) ) ) ) ) )
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Word file reader.
 */
final class Docx_Reader {

	const NS_W   = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	const NS_R   = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	const NS_MC  = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
	const NS_WP  = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
	const NS_A   = 'http://schemas.openxmlformats.org/drawingml/2006/main';
	const NS_PIC = 'http://schemas.openxmlformats.org/drawingml/2006/picture';
	const NS_V   = 'urn:schemas-microsoft-com:vml';
	const NS_PR  = 'http://schemas.openxmlformats.org/package/2006/relationships';

	/** Largest part of the zip that will be read, in bytes. */
	const MAX_PART = 52428800; // 50 MB.

	/** @var \ZipArchive */
	private $zip;

	/** @var array Relationship id => array( 'target' => ..., 'external' => bool ). */
	private $rels = array();

	/** @var array numId => array( ilvl => numFmt ). */
	private $numbering = array();

	/** @var array Style id => array( 'b' => ?bool, 'i' => ?bool, 'caps' => ?bool, 'based' => id, 'outline' => int, 'num' => array|null ). */
	private $styles = array();

	/** @var string Default paragraph style id. */
	private $default_style = '';

	/** @var array Document defaults for runs. */
	private $defaults = array(
		'b'    => false,
		'i'    => false,
		'caps' => false,
	);

	/** @var \DOMXPath */
	private $xp;

	/** @var array Complex field state while reading a paragraph: stack of hrefs. */
	private $field_href = array();

	/** @var array Field stack: each entry array( 'instr' => string, 'href' => string, 'state' => 'instr'|'result' ). */
	private $fields = array();

	/**
	 * Read a .docx file.
	 *
	 * @param string $file Path to the file.
	 * @return array List of nodes.
	 * @throws \RuntimeException When the file isn't a readable Word document.
	 */
	public function read( $file ) {
		if ( ! class_exists( '\\ZipArchive' ) ) {
			throw new \RuntimeException( 'This server\'s PHP has no Zip support, which is needed to read Word files.' );
		}
		$this->zip = new \ZipArchive();
		if ( true !== $this->zip->open( $file ) ) {
			throw new \RuntimeException( 'That file couldn\'t be opened. Is it a Word (.docx) file?' );
		}
		$doc_path = $this->main_part();
		$xml      = $this->part( $doc_path );
		if ( null === $xml ) {
			throw new \RuntimeException( 'That file doesn\'t look like a Word (.docx) document.' );
		}
		$this->rels = $this->read_rels( $doc_path );
		$this->read_styles();
		$this->read_numbering();

		$dom = $this->load_xml( $xml );
		if ( ! $dom ) {
			throw new \RuntimeException( 'The Word document couldn\'t be read.' );
		}
		$this->xp = new \DOMXPath( $dom );
		$this->xp->registerNamespace( 'w', self::NS_W );

		$body = $this->xp->query( '/w:document/w:body' )->item( 0 );
		if ( ! $body ) {
			throw new \RuntimeException( 'The Word document has no body.' );
		}
		return $this->blocks( $body );
	}

	/**
	 * Bytes of an image (or any part) by its path in the zip.
	 *
	 * @param string $path Path such as word/media/image1.png.
	 * @return string|null
	 */
	public function file_bytes( $path ) {
		return $this->part( $path );
	}

	/**
	 * Close the zip.
	 */
	public function close() {
		if ( $this->zip ) {
			$this->zip->close();
			$this->zip = null;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Package parts                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Path of the main document part, from _rels/.rels.
	 *
	 * @return string
	 */
	private function main_part() {
		$rels = $this->part( '_rels/.rels' );
		if ( null !== $rels ) {
			$dom = $this->load_xml( $rels );
			if ( $dom ) {
				foreach ( $dom->getElementsByTagNameNS( self::NS_PR, 'Relationship' ) as $rel ) {
					if ( '/officeDocument' === substr( $rel->getAttribute( 'Type' ), -15 ) ) {
						return ltrim( $rel->getAttribute( 'Target' ), '/' );
					}
				}
			}
		}
		return 'word/document.xml';
	}

	/**
	 * Contents of one part of the zip, or null.
	 *
	 * @param string $path Path inside the zip.
	 * @return string|null
	 */
	private function part( $path ) {
		$stat = $this->zip->statName( $path );
		if ( ! $stat || $stat['size'] > self::MAX_PART ) {
			return null;
		}
		$data = $this->zip->getFromName( $path );
		return false === $data ? null : $data;
	}

	/**
	 * Parse XML safely (no network, no entity expansion).
	 *
	 * @param string $xml XML text.
	 * @return \DOMDocument|null
	 */
	private function load_xml( $xml ) {
		if ( preg_match( '/<!DOCTYPE/i', substr( $xml, 0, 2048 ) ) ) {
			return null;
		}
		$dom  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $ok ? $dom : null;
	}

	/**
	 * Relationships of a part.
	 *
	 * @param string $part Part path, such as word/document.xml.
	 * @return array
	 */
	private function read_rels( $part ) {
		$dir  = dirname( $part );
		$path = ( '.' === $dir ? '' : $dir . '/' ) . '_rels/' . basename( $part ) . '.rels';
		$xml  = $this->part( $path );
		$out  = array();
		if ( null === $xml ) {
			return $out;
		}
		$dom = $this->load_xml( $xml );
		if ( ! $dom ) {
			return $out;
		}
		foreach ( $dom->getElementsByTagNameNS( self::NS_PR, 'Relationship' ) as $rel ) {
			$external = 'External' === $rel->getAttribute( 'TargetMode' );
			$target   = $rel->getAttribute( 'Target' );
			if ( ! $external ) {
				$target = self::join_path( $dir, $target );
			}
			$out[ $rel->getAttribute( 'Id' ) ] = array(
				'target'   => $target,
				'external' => $external,
			);
		}
		return $out;
	}

	/**
	 * Resolve a relative target against a folder inside the zip.
	 *
	 * @param string $dir    Folder, such as word.
	 * @param string $target Target, such as media/image1.png or ../media/x.png.
	 * @return string
	 */
	public static function join_path( $dir, $target ) {
		if ( '' !== $target && '/' === $target[0] ) {
			$path = ltrim( $target, '/' );
		} else {
			$path = ( '.' === $dir || '' === $dir ? '' : $dir . '/' ) . $target;
		}
		$parts = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $parts );
				continue;
			}
			$parts[] = $seg;
		}
		return implode( '/', $parts );
	}

	/**
	 * Styles: bold, italic, caps, outline level and numbering, with basedOn.
	 */
	private function read_styles() {
		$xml = $this->part( 'word/styles.xml' );
		if ( null === $xml ) {
			return;
		}
		$dom = $this->load_xml( $xml );
		if ( ! $dom ) {
			return;
		}
		$xp = new \DOMXPath( $dom );
		$xp->registerNamespace( 'w', self::NS_W );

		$rpr = $xp->query( '/w:styles/w:docDefaults/w:rPrDefault/w:rPr' )->item( 0 );
		if ( $rpr ) {
			foreach ( array( 'b', 'i', 'caps' ) as $key ) {
				$v = $this->toggle( $rpr, $key );
				if ( null !== $v ) {
					$this->defaults[ $key ] = $v;
				}
			}
		}

		foreach ( $xp->query( '/w:styles/w:style' ) as $style ) {
			$id   = $style->getAttributeNS( self::NS_W, 'styleId' );
			$type = $style->getAttributeNS( self::NS_W, 'type' );
			if ( '' === $id ) {
				continue;
			}
			$entry = array(
				'type'    => $type,
				'b'       => null,
				'i'       => null,
				'caps'    => null,
				'based'   => '',
				'outline' => 0,
				'num'     => null,
				'name'    => '',
			);
			$name = $this->child( $style, 'name' );
			if ( $name ) {
				$entry['name'] = $name->getAttributeNS( self::NS_W, 'val' );
			}
			$based = $this->child( $style, 'basedOn' );
			if ( $based ) {
				$entry['based'] = $based->getAttributeNS( self::NS_W, 'val' );
			}
			$rpr = $this->child( $style, 'rPr' );
			if ( $rpr ) {
				foreach ( array( 'b', 'i', 'caps' ) as $key ) {
					$entry[ $key ] = $this->toggle( $rpr, $key );
				}
			}
			$ppr = $this->child( $style, 'pPr' );
			if ( $ppr ) {
				$ol = $this->child( $ppr, 'outlineLvl' );
				if ( $ol ) {
					$entry['outline'] = (int) $ol->getAttributeNS( self::NS_W, 'val' ) + 1;
				}
				$entry['num'] = $this->num_pr( $ppr );
			}
			if ( ! $entry['outline'] && preg_match( '/^heading\s*([1-6])$/i', $entry['name'], $m ) ) {
				$entry['outline'] = (int) $m[1];
			}
			if ( 'paragraph' === $type && '1' === $style->getAttributeNS( self::NS_W, 'default' ) ) {
				$this->default_style = $id;
			}
			$this->styles[ $id ] = $entry;
		}
	}

	/**
	 * Numbering: which lists are bullets and which are numbered.
	 */
	private function read_numbering() {
		$xml = $this->part( 'word/numbering.xml' );
		if ( null === $xml ) {
			return;
		}
		$dom = $this->load_xml( $xml );
		if ( ! $dom ) {
			return;
		}
		$xp = new \DOMXPath( $dom );
		$xp->registerNamespace( 'w', self::NS_W );
		$abstract = array();
		foreach ( $xp->query( '/w:numbering/w:abstractNum' ) as $an ) {
			$levels = array();
			foreach ( $xp->query( 'w:lvl', $an ) as $lvl ) {
				$fmt = $xp->query( 'w:numFmt', $lvl )->item( 0 );
				$levels[ (int) $lvl->getAttributeNS( self::NS_W, 'ilvl' ) ] = $fmt ? $fmt->getAttributeNS( self::NS_W, 'val' ) : 'bullet';
			}
			$abstract[ $an->getAttributeNS( self::NS_W, 'abstractNumId' ) ] = $levels;
		}
		foreach ( $xp->query( '/w:numbering/w:num' ) as $num ) {
			$ref = $xp->query( 'w:abstractNumId', $num )->item( 0 );
			if ( ! $ref ) {
				continue;
			}
			$aid = $ref->getAttributeNS( self::NS_W, 'val' );
			$this->numbering[ $num->getAttributeNS( self::NS_W, 'numId' ) ] = isset( $abstract[ $aid ] ) ? $abstract[ $aid ] : array();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Body                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Read block-level content (paragraphs and tables) inside an element.
	 *
	 * @param \DOMNode $parent Element.
	 * @return array
	 */
	private function blocks( \DOMNode $parent ) {
		$out = array();
		foreach ( $parent->childNodes as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			if ( self::NS_W === $node->namespaceURI ) {
				switch ( $node->localName ) {
					case 'p':
						$out[] = $this->paragraph( $node );
						break;
					case 'tbl':
						$out[] = $this->table( $node );
						break;
					case 'sdt':
						$content = $this->child( $node, 'sdtContent' );
						if ( $content ) {
							$out = array_merge( $out, $this->blocks( $content ) );
						}
						break;
					case 'customXml':
					case 'ins':
					case 'smartTag':
						$out = array_merge( $out, $this->blocks( $node ) );
						break;
				}
			} elseif ( self::NS_MC === $node->namespaceURI && 'AlternateContent' === $node->localName ) {
				$choice = $this->alternate( $node );
				if ( $choice ) {
					$out = array_merge( $out, $this->blocks( $choice ) );
				}
			}
		}
		return $out;
	}

	/**
	 * A table.
	 *
	 * @param \DOMElement $tbl w:tbl.
	 * @return array
	 */
	private function table( \DOMElement $tbl ) {
		$rows = array();
		foreach ( $this->children( $tbl, 'tr' ) as $tr ) {
			$header = false;
			$trpr   = $this->child( $tr, 'trPr' );
			if ( $trpr && $this->child( $trpr, 'tblHeader' ) ) {
				$header = true;
			}
			$cells = array();
			foreach ( $tr->childNodes as $tc ) {
				if ( ! $tc instanceof \DOMElement || self::NS_W !== $tc->namespaceURI ) {
					continue;
				}
				if ( 'sdt' === $tc->localName ) {
					$content = $this->child( $tc, 'sdtContent' );
					$tc      = $content ? $this->child( $content, 'tc' ) : null;
					if ( ! $tc ) {
						continue;
					}
				}
				if ( 'tc' !== $tc->localName ) {
					continue;
				}
				$span  = 1;
				$merge = '';
				$tcpr  = $this->child( $tc, 'tcPr' );
				if ( $tcpr ) {
					$gs = $this->child( $tcpr, 'gridSpan' );
					if ( $gs ) {
						$span = max( 1, (int) $gs->getAttributeNS( self::NS_W, 'val' ) );
					}
					$vm = $this->child( $tcpr, 'vMerge' );
					if ( $vm ) {
						$merge = 'restart' === $vm->getAttributeNS( self::NS_W, 'val' ) ? 'restart' : 'continue';
					}
				}
				$cells[] = array(
					'span'  => $span,
					'merge' => $merge,
					'nodes' => $this->blocks( $tc ),
				);
			}
			$rows[] = array(
				'header' => $header,
				'cells'  => $cells,
			);
		}
		return array(
			'type' => 'table',
			'rows' => $rows,
		);
	}

	/**
	 * A paragraph, with its runs, pictures and text boxes.
	 *
	 * @param \DOMElement $p w:p.
	 * @return array
	 */
	private function paragraph( \DOMElement $p ) {
		$style   = '';
		$list    = null;
		$align   = '';
		$p_props = array();
		$ppr     = $this->child( $p, 'pPr' );
		$num     = null;
		$outline = 0;
		if ( $ppr ) {
			$ps = $this->child( $ppr, 'pStyle' );
			if ( $ps ) {
				$style = $ps->getAttributeNS( self::NS_W, 'val' );
			}
			$jc = $this->child( $ppr, 'jc' );
			if ( $jc ) {
				$align = $jc->getAttributeNS( self::NS_W, 'val' );
			}
			$num = $this->num_pr( $ppr );
			$ol  = $this->child( $ppr, 'outlineLvl' );
			if ( $ol ) {
				$outline = (int) $ol->getAttributeNS( self::NS_W, 'val' ) + 1;
			}
			$rpr = $this->child( $ppr, 'rPr' );
			unset( $rpr ); // Paragraph mark formatting doesn't apply to the text.
		}
		$style_id = '' !== $style ? $style : $this->default_style;
		if ( ! $outline ) {
			$outline = $this->style_value( $style_id, 'outline' );
		}
		if ( null === $num ) {
			$num = $this->style_value( $style_id, 'num' );
		}
		if ( is_array( $num ) && '' !== $num['id'] && '0' !== $num['id'] ) {
			$fmt  = isset( $this->numbering[ $num['id'] ][ $num['level'] ] ) ? $this->numbering[ $num['id'] ][ $num['level'] ] : 'bullet';
			$list = array(
				'ordered' => ! in_array( $fmt, array( 'bullet', 'none', '' ), true ),
				'level'   => $num['level'],
				'id'      => $num['id'],
			);
		}
		foreach ( array( 'b', 'i', 'caps' ) as $key ) {
			$v                = $this->style_value( $style_id, $key );
			$p_props[ $key ]  = null === $v ? $this->defaults[ $key ] : $v;
		}

		$node         = array(
			'type'    => 'p',
			'style'   => $style,
			'outline' => $outline > 6 ? 0 : (int) $outline,
			'list'    => $list,
			'align'   => $align,
			'runs'    => array(),
			'images'  => array(),
			'boxes'   => array(),
		);
		$this->fields = array();
		$this->inline( $p, $node, $p_props, '' );
		return $node;
	}

	/**
	 * Walk the inline content of a paragraph (runs, links, fields).
	 *
	 * @param \DOMElement $parent  Element.
	 * @param array       $node    Paragraph being built.
	 * @param array       $p_props Formatting from the paragraph's style.
	 * @param string      $href    Link around this content.
	 */
	private function inline( \DOMElement $parent, array &$node, array $p_props, $href ) {
		foreach ( $parent->childNodes as $el ) {
			if ( ! $el instanceof \DOMElement ) {
				continue;
			}
			if ( self::NS_MC === $el->namespaceURI && 'AlternateContent' === $el->localName ) {
				$choice = $this->alternate( $el );
				if ( $choice ) {
					$this->inline( $choice, $node, $p_props, $href );
				}
				continue;
			}
			if ( self::NS_W !== $el->namespaceURI ) {
				continue;
			}
			switch ( $el->localName ) {
				case 'r':
					$this->run( $el, $node, $p_props, $href );
					break;
				case 'hyperlink':
					$link = '';
					$rid  = $el->getAttributeNS( self::NS_R, 'id' );
					if ( '' !== $rid && isset( $this->rels[ $rid ] ) && $this->rels[ $rid ]['external'] ) {
						$link = $this->rels[ $rid ]['target'];
					}
					$this->inline( $el, $node, $p_props, '' !== $link ? $link : $href );
					break;
				case 'fldSimple':
					$link = self::field_link( $el->getAttributeNS( self::NS_W, 'instr' ) );
					$this->inline( $el, $node, $p_props, '' !== $link ? $link : $href );
					break;
				case 'ins':
				case 'smartTag':
				case 'customXml':
				case 'bdo':
				case 'dir':
					$this->inline( $el, $node, $p_props, $href );
					break;
				case 'sdt':
					$content = $this->child( $el, 'sdtContent' );
					if ( $content ) {
						$this->inline( $content, $node, $p_props, $href );
					}
					break;
			}
		}
	}

	/**
	 * A run of text with one formatting.
	 *
	 * @param \DOMElement $r       w:r.
	 * @param array       $node    Paragraph being built.
	 * @param array       $p_props Formatting from the paragraph's style.
	 * @param string      $href    Link around this run.
	 */
	private function run( \DOMElement $r, array &$node, array $p_props, $href ) {
		$props = $p_props;
		$sup   = false;
		$sub   = false;
		$rpr   = $this->child( $r, 'rPr' );
		if ( $rpr ) {
			$rs = $this->child( $rpr, 'rStyle' );
			if ( $rs ) {
				foreach ( array( 'b', 'i', 'caps' ) as $key ) {
					$v = $this->style_value( $rs->getAttributeNS( self::NS_W, 'val' ), $key );
					if ( null !== $v ) {
						$props[ $key ] = $v;
					}
				}
			}
			foreach ( array( 'b', 'i', 'caps' ) as $key ) {
				$v = $this->toggle( $rpr, $key );
				if ( null !== $v ) {
					$props[ $key ] = $v;
				}
			}
			$va = $this->child( $rpr, 'vertAlign' );
			if ( $va ) {
				$v   = $va->getAttributeNS( self::NS_W, 'val' );
				$sup = 'superscript' === $v;
				$sub = 'subscript' === $v;
			}
			if ( $this->child( $rpr, 'vanish' ) || $this->child( $rpr, 'webHidden' ) ) {
				return;
			}
		}

		// A link from a complex field (HYPERLINK) that this run is the result of.
		$field_href = $this->current_field_href();
		if ( '' !== $field_href ) {
			$href = $field_href;
		}

		foreach ( $r->childNodes as $el ) {
			if ( ! $el instanceof \DOMElement ) {
				continue;
			}
			if ( self::NS_MC === $el->namespaceURI && 'AlternateContent' === $el->localName ) {
				$choice = $this->alternate( $el );
				if ( $choice ) {
					$this->objects( $choice, $node );
				}
				continue;
			}
			if ( self::NS_W !== $el->namespaceURI ) {
				continue;
			}
			switch ( $el->localName ) {
				case 't':
					if ( $this->in_field_instruction() ) {
						break;
					}
					$this->add_text( $node, $el->textContent, $props, $sup, $sub, $href );
					break;
				case 'instrText':
					$this->field_instruction( $el->textContent );
					break;
				case 'fldChar':
					$this->field_char( $el->getAttributeNS( self::NS_W, 'fldCharType' ) );
					$field_href = $this->current_field_href();
					if ( '' !== $field_href ) {
						$href = $field_href;
					}
					break;
				case 'tab':
				case 'ptab':
					$this->add_text( $node, ' ', $props, $sup, $sub, $href );
					break;
				case 'br':
				case 'cr':
					$type = $el->getAttributeNS( self::NS_W, 'type' );
					if ( 'page' !== $type && 'column' !== $type ) {
						$node['runs'][] = array( 'br' => true );
					}
					break;
				case 'noBreakHyphen':
					$this->add_text( $node, '-', $props, $sup, $sub, $href );
					break;
				case 'softHyphen':
					break;
				case 'sym':
					$char = hexdec( $el->getAttributeNS( self::NS_W, 'char' ) );
					if ( $char >= 0xF000 ) {
						$char -= 0xF000;
					}
					if ( $char > 31 && $char < 0x110000 ) {
						$this->add_text( $node, mb_chr( $char, 'UTF-8' ), $props, $sup, $sub, $href );
					}
					break;
				case 'drawing':
				case 'pict':
				case 'object':
					$this->objects( $el, $node );
					break;
			}
		}
	}

	/**
	 * Add text to the paragraph, joining it to the previous run when the
	 * formatting is the same.
	 *
	 * @param array  $node  Paragraph.
	 * @param string $text  Text.
	 * @param array  $props Formatting.
	 * @param bool   $sup   Superscript.
	 * @param bool   $sub   Subscript.
	 * @param string $href  Link.
	 */
	private function add_text( array &$node, $text, array $props, $sup, $sub, $href ) {
		if ( '' === $text ) {
			return;
		}
		$run = array(
			't'    => $text,
			'b'    => (bool) $props['b'],
			'i'    => (bool) $props['i'],
			'caps' => (bool) $props['caps'],
			'sup'  => $sup,
			'sub'  => $sub,
			'href' => (string) $href,
		);
		$last = count( $node['runs'] ) - 1;
		if ( $last >= 0 && isset( $node['runs'][ $last ]['t'] ) ) {
			$prev = $node['runs'][ $last ];
			unset( $prev['t'] );
			$cmp = $run;
			unset( $cmp['t'] );
			if ( $prev === $cmp ) {
				$node['runs'][ $last ]['t'] .= $text;
				return;
			}
		}
		$node['runs'][] = $run;
	}

	/**
	 * Pictures and text boxes inside a drawing, VML picture or embedded object.
	 *
	 * @param \DOMElement $el   Element.
	 * @param array       $node Paragraph being built.
	 */
	private function objects( \DOMElement $el, array &$node ) {
		// Text boxes, outermost only (a text box can hold a picture with its own).
		$boxes = array();
		foreach ( $el->getElementsByTagNameNS( self::NS_W, 'txbxContent' ) as $box ) {
			$inside = false;
			for ( $up = $box->parentNode; $up && $up !== $el; $up = $up->parentNode ) {
				if ( $up instanceof \DOMElement && self::NS_W === $up->namespaceURI && 'txbxContent' === $up->localName ) {
					$inside = true;
					break;
				}
				if ( $up instanceof \DOMElement && self::NS_MC === $up->namespaceURI && 'Fallback' === $up->localName ) {
					$inside = true;
					break;
				}
			}
			if ( ! $inside ) {
				$boxes[] = $box;
			}
		}

		// DrawingML pictures.
		foreach ( $el->getElementsByTagNameNS( self::NS_A, 'blip' ) as $blip ) {
			if ( $this->inside_any( $blip, $boxes, $el ) ) {
				continue;
			}
			$rid = $blip->getAttributeNS( self::NS_R, 'embed' );
			if ( '' === $rid || ! isset( $this->rels[ $rid ] ) || $this->rels[ $rid ]['external'] ) {
				continue;
			}
			$alt = '';
			$cx  = 0;
			$cy  = 0;
			// Description: the picture's own, then the drawing's.
			for ( $up = $blip->parentNode; $up; $up = $up->parentNode ) {
				if ( ! $up instanceof \DOMElement ) {
					break;
				}
				if ( self::NS_PIC === $up->namespaceURI && 'pic' === $up->localName ) {
					$c = $up->getElementsByTagNameNS( self::NS_PIC, 'cNvPr' )->item( 0 );
					if ( $c ) {
						$alt = self::pick_alt( $c->getAttribute( 'descr' ), $c->getAttribute( 'title' ) );
					}
					$ext = $up->getElementsByTagNameNS( self::NS_A, 'ext' )->item( 0 );
					if ( $ext ) {
						$cx = (int) $ext->getAttribute( 'cx' );
						$cy = (int) $ext->getAttribute( 'cy' );
					}
				}
				if ( self::NS_WP === $up->namespaceURI && ( 'inline' === $up->localName || 'anchor' === $up->localName ) ) {
					$ext = $this->first_child_ns( $up, self::NS_WP, 'extent' );
					if ( $ext && ( ! $cx || ! $cy ) ) {
						$cx = (int) $ext->getAttribute( 'cx' );
						$cy = (int) $ext->getAttribute( 'cy' );
					}
					if ( '' === $alt ) {
						$doc_pr = $this->first_child_ns( $up, self::NS_WP, 'docPr' );
						if ( $doc_pr ) {
							$alt = self::pick_alt( $doc_pr->getAttribute( 'descr' ), $doc_pr->getAttribute( 'title' ) );
						}
					}
					break;
				}
			}
			$node['images'][] = array(
				'path' => $this->rels[ $rid ]['target'],
				'alt'  => $alt,
				'cx'   => $cx,
				'cy'   => $cy,
			);
		}

		// VML pictures (older files and some fallbacks).
		foreach ( $el->getElementsByTagNameNS( self::NS_V, 'imagedata' ) as $img ) {
			if ( $this->inside_any( $img, $boxes, $el ) || $this->in_fallback( $img, $el ) ) {
				continue;
			}
			$rid = $img->getAttributeNS( self::NS_R, 'id' );
			if ( '' === $rid ) {
				$rid = $img->getAttributeNS( self::NS_R, 'pict' );
			}
			if ( '' === $rid || ! isset( $this->rels[ $rid ] ) || $this->rels[ $rid ]['external'] ) {
				continue;
			}
			// Skip a VML copy of a picture already found as DrawingML.
			$path = $this->rels[ $rid ]['target'];
			$dup  = false;
			foreach ( $node['images'] as $seen ) {
				if ( $seen['path'] === $path ) {
					$dup = true;
					break;
				}
			}
			if ( $dup ) {
				continue;
			}
			list( $cx, $cy ) = self::vml_size( $img->parentNode instanceof \DOMElement ? $img->parentNode->getAttribute( 'style' ) : '' );
			$node['images'][] = array(
				'path' => $path,
				'alt'  => self::pick_alt( $img->getAttributeNS( 'urn:schemas-microsoft-com:office:office', 'title' ), '' ),
				'cx'   => $cx,
				'cy'   => $cy,
			);
		}

		foreach ( $boxes as $box ) {
			$content = $this->blocks( $box );
			if ( $content ) {
				$node['boxes'][] = $content;
			}
		}
	}

	/**
	 * Width and height in EMU from a VML style such as "width:120pt;height:80pt".
	 *
	 * @param string $style VML style.
	 * @return array
	 */
	private static function vml_size( $style ) {
		$out = array( 0, 0 );
		foreach ( array( 'width' => 0, 'height' => 1 ) as $prop => $i ) {
			if ( preg_match( '/' . $prop . '\s*:\s*([\d.]+)(pt|in|px|cm|mm)?/i', $style, $m ) ) {
				$v    = (float) $m[1];
				$unit = isset( $m[2] ) ? strtolower( $m[2] ) : 'px';
				$per  = array(
					'pt' => 12700,
					'in' => 914400,
					'px' => 9525,
					'cm' => 360000,
					'mm' => 36000,
				);
				$out[ $i ] = (int) round( $v * $per[ $unit ] );
			}
		}
		return $out;
	}

	/**
	 * A picture's description, leaving out Word's automatic captions.
	 *
	 * @param string $descr Description.
	 * @param string $title Title.
	 * @return string
	 */
	public static function pick_alt( $descr, $title ) {
		foreach ( array( $descr, $title ) as $text ) {
			$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
			// "A flag flying on a flagpole Description automatically generated".
			$text = trim( preg_replace( '/\s*(Description|Text|Graphical user interface|Diagram)?\s*automatically generated\.?$/i', '', $text ) );
			$text = trim( preg_replace( '/\s*with (medium|low|high) confidence\.?$/i', '', $text ) );
			if ( '' !== $text && ! preg_match( '/^(image|picture|graphic|logo|chart)\s*\d*$/i', $text ) && ! preg_match( '/\.(jpe?g|png|gif|bmp|emf|wmf|tiff?)$/i', $text ) ) {
				return $text;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Fields (HYPERLINK as a complex field)                               */
	/* ------------------------------------------------------------------ */

	/**
	 * A fldChar: begin, separate or end.
	 *
	 * @param string $type Type.
	 */
	private function field_char( $type ) {
		if ( 'begin' === $type ) {
			$this->fields[] = array(
				'instr' => '',
				'href'  => '',
				'state' => 'instr',
			);
		} elseif ( 'separate' === $type && $this->fields ) {
			$i                            = count( $this->fields ) - 1;
			$this->fields[ $i ]['state'] = 'result';
			$this->fields[ $i ]['href']  = self::field_link( $this->fields[ $i ]['instr'] );
		} elseif ( 'end' === $type && $this->fields ) {
			array_pop( $this->fields );
		}
	}

	/**
	 * Field instruction text.
	 *
	 * @param string $text Text.
	 */
	private function field_instruction( $text ) {
		if ( $this->fields ) {
			$this->fields[ count( $this->fields ) - 1 ]['instr'] .= $text;
		}
	}

	/**
	 * Is the current text inside a field's instruction (not its shown result)?
	 *
	 * @return bool
	 */
	private function in_field_instruction() {
		foreach ( $this->fields as $f ) {
			if ( 'instr' === $f['state'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The link of the innermost HYPERLINK field being shown.
	 *
	 * @return string
	 */
	private function current_field_href() {
		for ( $i = count( $this->fields ) - 1; $i >= 0; $i-- ) {
			if ( 'result' === $this->fields[ $i ]['state'] && '' !== $this->fields[ $i ]['href'] ) {
				return $this->fields[ $i ]['href'];
			}
		}
		return '';
	}

	/**
	 * Address from a field instruction such as HYPERLINK "https://..." \t "_blank".
	 *
	 * @param string $instr Instruction.
	 * @return string
	 */
	public static function field_link( $instr ) {
		if ( preg_match( '/^\s*HYPERLINK\s+(?:\\\\[a-z]\s+"[^"]*"\s+)*"([^"]+)"/i', (string) $instr, $m ) && ! preg_match( '/\\\\l\s/', $instr ) ) {
			return $m[1];
		}
		if ( preg_match( '/^\s*HYPERLINK\s+(\S+)/i', (string) $instr, $m ) && '\\' !== $m[1][0] ) {
			return trim( $m[1], '"' );
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * The content to use from mc:AlternateContent: the first Choice, which is
	 * what current Word shows.
	 *
	 * @param \DOMElement $alt mc:AlternateContent.
	 * @return \DOMElement|null
	 */
	private function alternate( \DOMElement $alt ) {
		foreach ( $alt->childNodes as $c ) {
			if ( $c instanceof \DOMElement && self::NS_MC === $c->namespaceURI && 'Choice' === $c->localName ) {
				return $c;
			}
		}
		foreach ( $alt->childNodes as $c ) {
			if ( $c instanceof \DOMElement && self::NS_MC === $c->namespaceURI && 'Fallback' === $c->localName ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Is the node inside one of the given elements (but below $stop)?
	 *
	 * @param \DOMNode    $node  Node.
	 * @param array       $els   Elements.
	 * @param \DOMElement $stop  Element to stop at.
	 * @return bool
	 */
	private function inside_any( \DOMNode $node, array $els, \DOMElement $stop ) {
		if ( ! $els ) {
			return false;
		}
		for ( $up = $node->parentNode; $up && $up !== $stop; $up = $up->parentNode ) {
			foreach ( $els as $el ) {
				if ( $up === $el ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Is the node inside an mc:Fallback (below $stop)?
	 *
	 * @param \DOMNode    $node Node.
	 * @param \DOMElement $stop Element to stop at.
	 * @return bool
	 */
	private function in_fallback( \DOMNode $node, \DOMElement $stop ) {
		for ( $up = $node->parentNode; $up && $up !== $stop; $up = $up->parentNode ) {
			if ( $up instanceof \DOMElement && self::NS_MC === $up->namespaceURI && 'Fallback' === $up->localName ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A numPr inside a pPr.
	 *
	 * @param \DOMElement $ppr w:pPr.
	 * @return array|null array( 'id' => numId, 'level' => ilvl ) or null.
	 */
	private function num_pr( \DOMElement $ppr ) {
		$np = $this->child( $ppr, 'numPr' );
		if ( ! $np ) {
			return null;
		}
		$id    = $this->child( $np, 'numId' );
		$level = $this->child( $np, 'ilvl' );
		return array(
			'id'    => $id ? $id->getAttributeNS( self::NS_W, 'val' ) : '',
			'level' => $level ? min( 8, max( 0, (int) $level->getAttributeNS( self::NS_W, 'val' ) ) ) : 0,
		);
	}

	/**
	 * A style's value for a key, following basedOn.
	 *
	 * @param string $id  Style id.
	 * @param string $key Key.
	 * @return mixed
	 */
	private function style_value( $id, $key ) {
		$seen = array();
		while ( '' !== $id && isset( $this->styles[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			$v           = $this->styles[ $id ][ $key ];
			if ( null !== $v && 0 !== $v ) {
				return $v;
			}
			$id = $this->styles[ $id ]['based'];
		}
		return 'outline' === $key ? 0 : null;
	}

	/**
	 * A toggle property such as <w:b/> or <w:b w:val="0"/> in a run's properties.
	 *
	 * @param \DOMElement $rpr w:rPr.
	 * @param string      $key Property.
	 * @return bool|null
	 */
	private function toggle( \DOMElement $rpr, $key ) {
		$el = $this->child( $rpr, $key );
		if ( ! $el ) {
			return null;
		}
		$v = strtolower( $el->getAttributeNS( self::NS_W, 'val' ) );
		return ! in_array( $v, array( '0', 'false', 'off', 'none' ), true );
	}

	/**
	 * First child element in the w: namespace with this name.
	 *
	 * @param \DOMElement $el   Parent.
	 * @param string      $name Local name.
	 * @return \DOMElement|null
	 */
	private function child( \DOMElement $el, $name ) {
		return $this->first_child_ns( $el, self::NS_W, $name );
	}

	/**
	 * First child element with a namespace and name.
	 *
	 * @param \DOMElement $el   Parent.
	 * @param string      $ns   Namespace.
	 * @param string      $name Local name.
	 * @return \DOMElement|null
	 */
	private function first_child_ns( \DOMElement $el, $ns, $name ) {
		foreach ( $el->childNodes as $c ) {
			if ( $c instanceof \DOMElement && $ns === $c->namespaceURI && $name === $c->localName ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Child elements in the w: namespace with this name.
	 *
	 * @param \DOMElement $el   Parent.
	 * @param string      $name Local name.
	 * @return \DOMElement[]
	 */
	private function children( \DOMElement $el, $name ) {
		$out = array();
		foreach ( $el->childNodes as $c ) {
			if ( $c instanceof \DOMElement && self::NS_W === $c->namespaceURI && $name === $c->localName ) {
				$out[] = $c;
			}
		}
		return $out;
	}
}
