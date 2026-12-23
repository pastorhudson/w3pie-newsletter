<?php
/**
 * Turns what Docx_Reader read into a newsletter post: a title, an excerpt and
 * block editor content (headings, paragraphs, lists, pictures, tables,
 * quotes).
 *
 * Word files written for print rarely use Word's heading styles, so this
 * finds the structure the way a reader would:
 *
 * - The masthead (newsletter name, "December 2026", tagline, logos) becomes
 *   the post title, an intro line and a row of logos.
 * - The "In This Month's Issue" list is replaced by a linked table of
 *   contents built from the headings that were found.
 * - A bold line in capitals, or a bold line with a byline such as
 *   "2026 Calendar – Eugene Wilburn, KC3QWK", is a section heading. Its
 *   byline becomes a "By ..." line under it.
 * - Quotes in quote marks with a "– Name" line become quote blocks.
 * - Side-by-side tables (three months across a page) are split into one
 *   small table each, so they fit a phone.
 * - Text pasted from a PDF, broken into one paragraph per line, is joined
 *   back into paragraphs.
 *
 * Nothing here needs WordPress: pictures are handed to a callback that
 * returns where each one is (the Media Library on the site, files on disk in
 * the preview tool).
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Word-to-blocks converter.
 */
final class Converter {

	const MONTHS = array( 'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december' );

	/** Words kept in capitals when a heading in capitals is changed to title case. */
	const DEFAULT_ACRONYMS = 'ARRL, ARES, RACES, UARC, GMRS, FRS, POTA, SOTA, WWFF, IOTA, QRP, QRO, CW, DX, DXCC, SK, VE, VEC, HF, VHF, UHF, QSL, QSO, CQ, SSB, FM, AM, APRS, SDR, RF, FCC, EOC, NWS, ARRL, LOTW, USA, US, PA, WV, OH, MD, NY, DC, AI, II, III, IV, PC, TV, PIE, SWR, VNA, GPS, LED, USB, YL, XYL, OM';

	/** Smallest picture kept, in pixels (badges and icons are left out). */
	const MIN_IMAGE_PX = 40;

	/** @var array Options. */
	private $opt;

	/** @var array Heading ids used so far. */
	private $ids = array();

	/** @var array TOC entries from the Word file, normalized. */
	private $toc_norm = array();

	/** @var array Upper-case acronyms. */
	private $acronyms = array();

	/** @var array Things noticed while converting, for the import screen. */
	private $notes = array();

	/**
	 * @param array $options title_format ("%s" is "December 2026"), acronyms (comma separated).
	 */
	public function __construct( array $options = array() ) {
		$this->opt = array_merge(
			array(
				'title_format' => 'W3PIE Newsletter – %s',
				'acronyms'     => self::DEFAULT_ACRONYMS,
				'toc_title'    => 'In This Issue',
			),
			$options
		);
		foreach ( preg_split( '/[\s,]+/', strtoupper( (string) $this->opt['acronyms'] ) ) as $a ) {
			if ( '' !== $a ) {
				$this->acronyms[ $a ] = true;
			}
		}
	}

	/* ================================================================== */
	/* Public API                                                          */
	/* ================================================================== */

	/**
	 * Convert the reader's nodes into a newsletter.
	 *
	 * @param array $nodes        Nodes from Docx_Reader::read().
	 * @param array $fallback_date array( 'year' => 2026, 'month' => 12 ) used when the file doesn't say.
	 * @return array Keys: title, year, month, intro, excerpt, featured (image or null), blocks, headings, notes.
	 */
	public function convert( array $nodes, array $fallback_date = array() ) {
		$this->ids      = array( 'in-this-issue' => true );
		$this->notes    = array();
		$this->toc_norm = array();

		$units = $this->units( $nodes );
		$units = $this->join_broken_lines( $units );

		// Masthead and the Word table of contents.
		$toc_at = null;
		foreach ( $units as $i => $u ) {
			if ( $i > 25 ) {
				break;
			}
			if ( 'p' === $u['u'] && self::is_toc_title( $u['text'] ) ) {
				$toc_at = $i;
				break;
			}
		}
		$mast_end = null !== $toc_at ? $toc_at : $this->masthead_end( $units );
		$masthead = array_slice( $units, 0, $mast_end );
		$rest     = array_slice( $units, $mast_end );

		$toc_images = array();
		if ( null !== $toc_at ) {
			$n = 1;
			while ( $n < count( $rest ) ) {
				$u = $rest[ $n ];
				if ( 'img' === $u['u'] ) {
					$toc_images[] = $u;
					++$n;
					continue;
				}
				if ( 'p' !== $u['u'] || mb_strlen( $u['text'] ) > 80 || $this->heading_of( $u ) ) {
					break;
				}
				$this->toc_norm[ self::norm( $u['text'] ) ] = true;
				++$n;
			}
			$rest = array_merge( $toc_images, array_slice( $rest, $n ) );
		}

		// Date and title.
		$date  = $this->find_date( $masthead );
		$year  = $date ? $date[0] : ( isset( $fallback_date['year'] ) ? (int) $fallback_date['year'] : (int) gmdate( 'Y' ) );
		$month = $date ? $date[1] : ( isset( $fallback_date['month'] ) ? (int) $fallback_date['month'] : (int) gmdate( 'n' ) );
		$label = ucfirst( self::MONTHS[ $month - 1 ] ) . ' ' . $year;
		$title = sprintf( (string) $this->opt['title_format'], $label );

		// Masthead: the intro line(s) and the logos. The name and date lines
		// are the title.
		$intro       = array();
		$mast_images = array();
		foreach ( $masthead as $u ) {
			if ( 'img' === $u['u'] ) {
				$mast_images = array_merge( $mast_images, $u['imgs'] );
				continue;
			}
			if ( 'p' !== $u['u'] ) {
				continue;
			}
			$t = $u['text'];
			if ( preg_match( '/newsletter/i', $t ) && mb_strlen( $t ) <= 60 ) {
				continue;
			}
			if ( preg_match( '/^(' . implode( '|', self::MONTHS ) . ')\s*,?\s*\d{4}$/i', $t ) ) {
				continue;
			}
			$intro[] = $t;
		}

		$featured = null;
		if ( $mast_images ) {
			$featured = array_shift( $mast_images );
		}

		$blocks = array();
		foreach ( $intro as $t ) {
			$blocks[] = array(
				'k'     => 'p',
				'html'  => self::esc( $t ),
				'class' => 'w3pie-nl-intro',
			);
		}
		if ( $mast_images ) {
			$blocks[] = self::image_block( $mast_images );
		}
		$blocks[] = array( 'k' => 'toc' );

		$body   = self::sort_month_tables( $this->body( $rest ) );
		$blocks = array_merge( $blocks, $body );

		if ( ! $featured ) {
			$featured = self::first_image( $blocks );
		}

		// Table of contents from the headings.
		$headings = array();
		foreach ( $blocks as $b ) {
			if ( 'h' === $b['k'] && 2 === $b['level'] ) {
				$headings[] = array(
					'text' => $b['text'],
					'id'   => $b['id'],
				);
			}
		}
		foreach ( $blocks as $i => $b ) {
			if ( 'toc' === $b['k'] ) {
				if ( count( $headings ) < 2 ) {
					unset( $blocks[ $i ] );
				} else {
					$blocks[ $i ]['items'] = $headings;
				}
			}
		}
		$blocks = array_values( $blocks );

		$excerpt = trim( implode( ' ', $intro ) );
		if ( $headings ) {
			$names   = array_map(
				function ( $h ) {
					return $h['text'];
				},
				$headings
			);
			$excerpt = trim( ( '' !== $excerpt ? rtrim( $excerpt, '.' ) . '. ' : '' ) . 'In this issue: ' . implode( ', ', $names ) );
		}
		$excerpt = self::shorten( $excerpt, 300 );

		return array(
			'title'    => $title,
			'label'    => $label,
			'year'     => $year,
			'month'    => $month,
			'dated'    => (bool) $date,
			'intro'    => $intro,
			'excerpt'  => $excerpt,
			'featured' => $featured,
			'blocks'   => $blocks,
			'headings' => $headings,
			'notes'    => array_values( array_unique( $this->notes ) ),
		);
	}

	/**
	 * Render converted blocks as block editor markup.
	 *
	 * @param array    $blocks  Blocks from convert().
	 * @param callable $picture function( array $image ): ?array returning array( 'id' => int, 'url' => string, 'size' => 'large'|'full'|..., 'alt' => string ) or null to leave it out.
	 * @param string   $toc_title Heading of the table of contents.
	 * @return string
	 */
	public function render( array $blocks, callable $picture, $toc_title = null ) {
		$toc_title = null === $toc_title ? (string) $this->opt['toc_title'] : $toc_title;
		$out       = array();
		foreach ( $blocks as $b ) {
			$html = $this->render_block( $b, $picture, $toc_title );
			if ( '' !== $html ) {
				$out[] = $html;
			}
		}
		return implode( "\n\n", $out );
	}

	/* ================================================================== */
	/* Units: a flat list of paragraphs, pictures and tables               */
	/* ================================================================== */

	/**
	 * Flatten reader nodes into units. Each paragraph is followed by its
	 * pictures and then its text boxes' content.
	 *
	 * @param array $nodes Nodes.
	 * @return array
	 */
	private function units( array $nodes ) {
		$out = array();
		foreach ( $nodes as $n ) {
			if ( 'table' === $n['type'] ) {
				$out[] = array(
					'u'    => 't',
					'node' => $n,
				);
				continue;
			}
			foreach ( $this->para_units( $n ) as $u ) {
				$out[] = $u;
			}
			$imgs = $this->keep_images( $n['images'] );
			if ( $imgs ) {
				$out[] = array(
					'u'    => 'img',
					'imgs' => $imgs,
				);
			}
			foreach ( $n['boxes'] as $box ) {
				foreach ( $this->box_units( $this->units( $box ) ) as $u ) {
					$out[] = $u;
				}
			}
		}
		// Pictures next to each other become one group.
		$merged = array();
		foreach ( $out as $u ) {
			$last = count( $merged ) - 1;
			if ( 'img' === $u['u'] && $last >= 0 && 'img' === $merged[ $last ]['u'] ) {
				foreach ( $u['imgs'] as $img ) {
					$merged[ $last ]['imgs'][] = $img;
				}
				continue;
			}
			$merged[] = $u;
		}
		return $merged;
	}

	/**
	 * A text box of a few short lines (an address, a caption) reads as one
	 * paragraph with line breaks.
	 *
	 * @param array $units Units of the text box.
	 * @return array
	 */
	private function box_units( array $units ) {
		if ( count( $units ) < 2 || count( $units ) > 8 ) {
			return $units;
		}
		foreach ( $units as $u ) {
			if ( 'p' !== $u['u'] || $u['list'] || mb_strlen( $u['text'] ) > 60 || $this->heading_of( $u ) ) {
				return $units;
			}
		}
		$first         = $units[0];
		$first['text'] = implode( ' ', array_column( $units, 'text' ) );
		$first['html'] = implode( '<br>', array_column( $units, 'html' ) );
		$first['bold'] = false;
		return array( $first );
	}

	/**
	 * Paragraph units of one Word paragraph. A paragraph with an empty line
	 * in it (two line breaks) is split in two.
	 *
	 * @param array $n Paragraph node.
	 * @return array
	 */
	private function para_units( array $n ) {
		$parts   = array( array() );
		$pending = 0;
		foreach ( $n['runs'] as $r ) {
			if ( isset( $r['br'] ) ) {
				++$pending;
				continue;
			}
			if ( $pending >= 2 && self::runs_text( end( $parts ) ) !== '' ) {
				$parts[] = array();
			} elseif ( $pending ) {
				$parts[ count( $parts ) - 1 ][] = array( 'br' => true );
			}
			$pending                         = 0;
			$parts[ count( $parts ) - 1 ][] = $r;
		}
		$out = array();
		foreach ( $parts as $part_no => $runs ) {
			$text = self::runs_text( $runs );
			if ( '' === $text ) {
				continue;
			}
			$letters = 0;
			$bold    = 0;
			$italic  = 0;
			foreach ( $runs as $r ) {
				if ( ! isset( $r['t'] ) ) {
					continue;
				}
				$len      = mb_strlen( preg_replace( '/[\s\x{200B}\x{FEFF}\x{00A0}]+/u', '', $r['t'] ) );
				$letters += $len;
				if ( $r['b'] ) {
					$bold += $len;
				}
				if ( $r['i'] ) {
					$italic += $len;
				}
			}
			$out[] = array(
				'u'       => 'p',
				'text'    => $text,
				'html'    => $this->runs_html( $runs ),
				'runs'    => $runs,
				'bold'    => $letters > 0 && $bold === $letters,
				'italic'  => $letters > 0 && $italic === $letters,
				'list'    => $n['list'],
				'outline' => $n['outline'],
				'style'   => $n['style'],
				'split'   => $part_no > 0,
			);
		}
		return $out;
	}

	/**
	 * Pictures worth keeping: not tiny, and in a format browsers show.
	 *
	 * @param array $imgs Pictures.
	 * @return array
	 */
	private function keep_images( array $imgs ) {
		$out  = array();
		$seen = array();
		foreach ( $imgs as $img ) {
			if ( isset( $seen[ $img['path'] ] ) ) {
				continue;
			}
			$seen[ $img['path'] ] = true;
			$ext                  = strtolower( pathinfo( $img['path'], PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp' ), true ) ) {
				$this->notes[] = sprintf( 'Left out a picture saved in a format web browsers can\'t show (.%s). To include it, paste it into Word as a PNG or JPEG.', $ext );
				continue;
			}
			$w = $img['cx'] / 9525;
			$h = $img['cy'] / 9525;
			if ( $img['cx'] && $img['cy'] && min( $w, $h ) < self::MIN_IMAGE_PX ) {
				continue;
			}
			$out[] = $img;
		}
		return $out;
	}

	/**
	 * Join paragraphs that were one paragraph before being pasted from a PDF:
	 * a line that stops mid-sentence followed by one that starts in lower case.
	 *
	 * @param array $units Units.
	 * @return array
	 */
	private function join_broken_lines( array $units ) {
		$out = array();
		foreach ( $units as $u ) {
			$last = count( $out ) - 1;
			if ( 'p' === $u['u'] && $last >= 0 && 'p' === $out[ $last ]['u'] ) {
				$prev = $out[ $last ];
				$plen = mb_strlen( $prev['text'] );
				if ( ! $prev['list'] && ! $u['list'] && ! $prev['bold'] && ! $u['bold'] && ! $prev['outline'] && ! $u['outline'] && empty( $u['split'] )
					&& $plen >= 50
					&& ! preg_match( '/[.!?:;"”’)\]…]$/u', $prev['text'] )
					&& ( preg_match( '/^[a-z0-9]/u', $u['text'] )
						// A long line ending mid-sentence ("... my 150th session on" / "November 8, 2026. ...").
						|| ( $plen >= 70 && preg_match( '/\b(a|an|and|as|at|by|for|from|in|into|is|my|of|on|or|our|the|their|to|was|were|with|your)$/', $prev['text'] ) && mb_strlen( $u['text'] ) >= 20 && preg_match( '/^\p{Lu}/u', $u['text'] ) ) ) ) {
					$out[ $last ]['text'] .= ' ' . $u['text'];
					$out[ $last ]['html'] .= ' ' . $u['html'];
					$out[ $last ]['runs']  = array_merge( $prev['runs'], array( array( 't' => ' ', 'b' => false, 'i' => false, 'caps' => false, 'sup' => false, 'sub' => false, 'href' => '' ) ), $u['runs'] );
					continue;
				}
			}
			$out[] = $u;
		}
		return $out;
	}

	/**
	 * Where the masthead ends when the file has no "In this issue" list: at
	 * the first heading, within the first few lines.
	 *
	 * @param array $units Units.
	 * @return int
	 */
	private function masthead_end( array $units ) {
		$limit = min( 6, count( $units ) );
		$date  = false;
		for ( $i = 0; $i < $limit; $i++ ) {
			$u = $units[ $i ];
			if ( 'p' === $u['u'] && $this->find_date( array( $u ) ) ) {
				$date = $i;
			}
		}
		if ( false === $date ) {
			return 0;
		}
		// Everything up to the date line, plus a short tagline and logos right after it.
		$end = $date + 1;
		while ( $end < $limit && ( 'img' === $units[ $end ]['u'] || ( 'p' === $units[ $end ]['u'] && mb_strlen( $units[ $end ]['text'] ) <= 120 && ! $this->heading_of( $units[ $end ] ) ) ) ) {
			++$end;
		}
		return $end;
	}

	/**
	 * Month and year from the masthead, such as "DECEMBER 2026".
	 *
	 * @param array $units Units.
	 * @return array|null array( year, month ).
	 */
	private function find_date( array $units ) {
		foreach ( $units as $u ) {
			if ( 'p' !== $u['u'] ) {
				continue;
			}
			if ( preg_match( '/\b(' . implode( '|', self::MONTHS ) . ')\s*,?\s*(20\d\d)\b/i', $u['text'], $m ) ) {
				return array( (int) $m[2], array_search( strtolower( $m[1] ), self::MONTHS, true ) + 1 );
			}
		}
		return null;
	}

	/* ================================================================== */
	/* Body                                                                */
	/* ================================================================== */

	/**
	 * Build blocks from units.
	 *
	 * @param array $units Units.
	 * @return array
	 */
	private function body( array $units ) {
		$blocks       = array();
		$count        = count( $units );
		$group_labels = null;

		for ( $i = 0; $i < $count; $i++ ) {
			$u = $units[ $i ];

			if ( 'img' === $u['u'] ) {
				$caption = '';
				if ( 1 === count( $u['imgs'] ) && isset( $units[ $i + 1 ] ) && $this->is_caption( $units[ $i + 1 ] ) ) {
					$caption = $units[ $i + 1 ]['text'];
					++$i;
				}
				$blocks[] = self::image_block( $u['imgs'], $caption );
				continue;
			}

			if ( 't' === $u['u'] ) {
				// A one-row table of labels ("January | April | July") over a
				// side-by-side table: the labels head each part.
				$next = isset( $units[ $i + 1 ] ) && 't' === $units[ $i + 1 ]['u'] ? $units[ $i + 1 ]['node'] : null;
				if ( $next && 1 === count( $u['node']['rows'] ) ) {
					$labels = $this->row_labels( $u['node'] );
					$groups = $this->column_groups( $this->grid( $next ) );
					if ( count( $labels ) >= 2 && count( $labels ) === count( $groups ) ) {
						$group_labels = $labels;
						continue;
					}
				}
				$blocks       = array_merge( $blocks, $this->table_blocks( $u['node'], $group_labels ) );
				$group_labels = null;
				continue;
			}

			// Paragraphs.
			$heading = $this->heading_of( $u );
			if ( $heading ) {
				// "MY AMATEUR RADIO YEAR:" followed by "SERVICE & STATION ..." is one heading.
				if ( ':' === mb_substr( $heading['raw'], -1 ) && isset( $units[ $i + 1 ] ) && 'p' === $units[ $i + 1 ]['u'] ) {
					$h2 = $this->heading_of( $units[ $i + 1 ] );
					if ( $h2 && $h2['level'] === $heading['level'] ) {
						$heading = $this->heading_from( $heading['raw'] . ' ' . $h2['raw'], $h2['byline'], $heading['level'], $heading['caps'] && $h2['caps'] );
						++$i;
					}
				}
				$blocks[] = array(
					'k'     => 'h',
					'level' => $heading['level'],
					'text'  => $heading['text'],
					'id'    => $this->anchor( $heading['text'] ),
				);
				$byline = $heading['byline'];
				if ( '' === $byline && isset( $units[ $i + 1 ] ) ) {
					$byline = $this->byline_of( $units[ $i + 1 ] );
					if ( '' !== $byline ) {
						++$i;
					}
				}
				if ( '' !== $byline ) {
					$blocks[] = self::byline_block( $byline );
				}
				continue;
			}

			$quote = $this->quote_at( $units, $i );
			if ( $quote ) {
				$blocks[] = $quote['block'];
				$i        = $quote['end'];
				continue;
			}

			if ( self::is_separator( $u['text'] ) ) {
				$blocks[] = array( 'k' => 'sep' );
				continue;
			}

			if ( $u['list'] ) {
				$items = array();
				while ( $i < $count && 'p' === $units[ $i ]['u'] && $units[ $i ]['list'] && ! $this->heading_of( $units[ $i ] ) ) {
					$items[] = $units[ $i ];
					++$i;
				}
				--$i;
				$blocks[] = self::list_block( $items );
				continue;
			}

			$blocks[] = array(
				'k'    => 'p',
				'html' => $u['html'],
			);
		}

		// Drop separators at the start or end of a section and repeated ones.
		$out = array();
		foreach ( $blocks as $b ) {
			$last = count( $out ) - 1;
			if ( 'sep' === $b['k'] && ( $last < 0 || in_array( $out[ $last ]['k'], array( 'sep', 'h' ), true ) ) ) {
				continue;
			}
			if ( 'h' === $b['k'] && $last >= 0 && 'sep' === $out[ $last ]['k'] ) {
				array_pop( $out );
			}
			$out[] = $b;
		}
		return $out;
	}

	/* ---------------------------- Headings ---------------------------- */

	/**
	 * Is this paragraph a heading? Returns level, text, byline.
	 *
	 * @param array $u Unit.
	 * @return array|null
	 */
	private function heading_of( array $u ) {
		if ( 'p' !== $u['u'] ) {
			return null;
		}
		$text = $u['text'];
		$len  = mb_strlen( $text );
		if ( $len < 2 || $len > 160 || preg_match( '/_{3,}|^\[/', $text ) ) {
			return null;
		}
		if ( $u['outline'] >= 1 && $u['outline'] <= 6 && ! $u['list'] ) {
			$parts = self::split_byline( $text );
			return $this->heading_from( $parts[0], $parts[1], min( 4, $u['outline'] + 1 ), self::is_caps( $parts[0] ) );
		}
		if ( ! $u['bold'] || ( $u['list'] && $u['list']['ordered'] ) ) {
			return null;
		}
		if ( $len > 60 && preg_match( '/[.!?]["”’]?$/u', $text ) && ! self::is_caps( $text ) ) {
			return null;
		}
		$parts = self::split_byline( $text );
		$head  = $parts[0];
		$by    = $parts[1];
		if ( self::is_spaced_letters( $head ) ) {
			return null;
		}
		if ( self::is_caps( $head ) && ! $u['list'] ) {
			return $this->heading_from( $head, $by, 2, true );
		}
		if ( '' !== $by && self::has_callsign( $by ) && mb_strlen( $head ) <= 80 ) {
			return $this->heading_from( $head, $by, 2, false );
		}
		if ( isset( $this->toc_norm[ self::norm( $head ) ] ) && ! $u['list'] ) {
			return $this->heading_from( $head, $by, 2, false );
		}
		if ( $len <= 60 && ':' === mb_substr( $text, -1 ) && 1 === substr_count( $text, ':' ) ) {
			return $this->heading_from( rtrim( $text, ': ' ), '', 3, self::is_caps( $text ) );
		}
		return null;
	}

	/**
	 * Heading parts.
	 *
	 * @param string $raw    Heading text as written.
	 * @param string $byline Byline, if any.
	 * @param int    $level  Level.
	 * @param bool   $caps   Written in capitals (so title-case it).
	 * @return array
	 */
	private function heading_from( $raw, $byline, $level, $caps ) {
		$raw  = trim( $raw );
		$text = $caps ? $this->title_case( $raw ) : $raw;
		$text = rtrim( $text, ' :' );
		return array(
			'raw'    => $raw,
			'text'   => $text,
			'byline' => trim( $byline ),
			'level'  => $level,
			'caps'   => $caps,
		);
	}

	/**
	 * A byline right after a heading: "- Richard McKinney, NI3N" or a
	 * one-item bullet list with a name.
	 *
	 * @param array $u Unit.
	 * @return string
	 */
	private function byline_of( array $u ) {
		if ( 'p' !== $u['u'] || mb_strlen( $u['text'] ) > 80 ) {
			return '';
		}
		if ( preg_match( '/^[-–—]+\s*(\S.*)$/u', $u['text'], $m ) && ! preg_match( '/[.!?]$/', $m[1] ) ) {
			return $m[1];
		}
		if ( $u['list'] && ! $u['list']['ordered'] && $u['bold'] && ! preg_match( '/[.!?:]$/', $u['text'] ) && ( self::has_callsign( $u['text'] ) || mb_strlen( $u['text'] ) <= 40 ) ) {
			return $u['text'];
		}
		if ( preg_match( '/^by\s+(\S.{1,70})$/iu', $u['text'], $m ) && self::has_callsign( $m[1] ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Split "TITLE – Name, CALL" into the title and the byline.
	 *
	 * @param string $text Text.
	 * @return array array( title, byline ).
	 */
	public static function split_byline( $text ) {
		if ( preg_match( '/^(.+?)\s+(?:--|[–—-])\s+(\S.*)$/u', $text, $m ) ) {
			// Only a byline if the second part reads like a name or a source,
			// not the rest of the title ("SWaP-a-Thon – Recap").
			if ( self::has_callsign( $m[2] ) || preg_match( '#^(https?://|www\.)#i', $m[2] ) || ( self::is_caps( $m[1] ) && ! self::is_caps( $m[2] ) ) ) {
				return array( trim( $m[1] ), trim( $m[2] ) );
			}
		}
		return array( trim( $text ), '' );
	}

	/**
	 * Does the text hold an amateur radio call sign, such as KC3QWK or N1VA?
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function has_callsign( $text ) {
		return 1 === preg_match( '/\b(?:[A-Z]{1,2}\d[A-Z]{1,4}|\d[A-Z]\d[A-Z]{1,3})\b/', (string) $text );
	}

	/**
	 * Mostly capital letters?
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function is_caps( $text ) {
		$upper = preg_match_all( '/\p{Lu}/u', (string) $text );
		$lower = preg_match_all( '/\p{Ll}/u', (string) $text );
		return $upper >= 4 && $upper >= 0.8 * ( $upper + $lower );
	}

	/**
	 * Letters with spaces between them, like "P L E A S E   P R I N T".
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function is_spaced_letters( $text ) {
		$tokens = preg_split( '/\s+/u', trim( $text ) );
		if ( count( $tokens ) < 4 ) {
			return false;
		}
		$single = 0;
		foreach ( $tokens as $t ) {
			if ( 1 === mb_strlen( $t ) ) {
				++$single;
			}
		}
		return $single >= 0.7 * count( $tokens );
	}

	/**
	 * Heading in capitals to title case, keeping call signs, numbers and
	 * acronyms: "BRUCE BIGAM, KA3YGL, NOW A SILENT KEY" to
	 * "Bruce Bigam, KA3YGL, Now a Silent Key".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function title_case( $text ) {
		$small  = array( 'a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'from', 'in', 'into', 'nor', 'of', 'on', 'or', 'per', 'the', 'to', 'via', 'vs', 'with' );
		$tokens = preg_split( '/(\s+)/u', trim( $text ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$words  = array();
		foreach ( $tokens as $k => $t ) {
			if ( '' !== trim( $t ) ) {
				$words[] = $k;
			}
		}
		$first = reset( $words );
		$last  = end( $words );
		$after_colon = false;
		foreach ( $words as $k ) {
			$word         = $tokens[ $k ];
			$tokens[ $k ] = $this->case_word( $word, $small, $k === $first || $k === $last || $after_colon );
			$after_colon  = (bool) preg_match( '/[:?!]$/', $word );
		}
		return implode( '', $tokens );
	}

	/**
	 * One word (or hyphenated word) to title case.
	 *
	 * @param string $word      Word with any punctuation.
	 * @param array  $small     Small words.
	 * @param bool   $edge      First or last word (always capitalized).
	 * @return string
	 */
	private function case_word( $word, array $small, $edge ) {
		$parts = explode( '-', $word );
		foreach ( $parts as $n => $part ) {
			if ( ! preg_match( '/^(\W*)(.*?)(\W*)$/u', $part, $m ) ) {
				continue;
			}
			$core = $m[2];
			if ( '' === $core || preg_match( '/\d/', $core ) || preg_match( '/\p{Ll}/u', $core ) ) {
				continue; // Numbers, call signs and words already in mixed case stay as they are.
			}
			$bare = strtoupper( preg_replace( '/[’\']S$/u', '', $core ) );
			if ( isset( $this->acronyms[ $bare ] ) ) {
				$parts[ $n ] = $m[1] . $core . $m[3];
				continue;
			}
			$lower = mb_strtolower( $core );
			if ( ( ! $edge || $n > 0 ) && in_array( $lower, $small, true ) ) {
				$parts[ $n ] = $m[1] . $lower . $m[3];
				continue;
			}
			$parts[ $n ] = $m[1] . mb_strtoupper( mb_substr( $lower, 0, 1 ) ) . mb_substr( $lower, 1 ) . $m[3];
		}
		return implode( '-', $parts );
	}

	/**
	 * A unique id for a heading, for the table of contents.
	 *
	 * @param string $text Heading.
	 * @return string
	 */
	private function anchor( $text ) {
		$base = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( self::ascii( $text ) ) ), '-' );
		if ( '' === $base ) {
			$base = 'section';
		}
		$base = substr( $base, 0, 60 );
		$base = rtrim( $base, '-' );
		$id   = $base;
		$n    = 2;
		while ( isset( $this->ids[ $id ] ) ) {
			$id = $base . '-' . $n++;
		}
		$this->ids[ $id ] = true;
		return $id;
	}

	/* ----------------------------- Quotes ----------------------------- */

	/**
	 * A quote starting at unit $i: lines in quote marks and a "– Name" line.
	 *
	 * @param array $units Units.
	 * @param int   $i     Index.
	 * @return array|null array( 'block' => ..., 'end' => last index used ).
	 */
	private function quote_at( array $units, $i ) {
		$u = $units[ $i ];
		if ( $u['list'] || ! preg_match( '/^["“‘]/u', $u['text'] ) ) {
			return null;
		}
		$lines  = array();
		$total  = 0;
		$closed = false;
		$j      = $i;
		for ( ; $j < count( $units ) && count( $lines ) < 4; $j++ ) {
			$v = $units[ $j ];
			if ( 'p' !== $v['u'] || ( $j > $i && $v['list'] ) ) {
				break;
			}
			if ( $j > $i && '' !== self::attribution( $v ) ) {
				break;
			}
			$lines[] = $v['text'];
			$total  += mb_strlen( $v['text'] );
			if ( preg_match( '/["”’]\s*$/u', $v['text'] ) ) {
				$closed = true;
				++$j;
				break;
			}
		}
		if ( ! $lines || $total > 500 ) {
			return null;
		}
		$cite = '';
		if ( isset( $units[ $j ] ) ) {
			$cite = self::attribution( $units[ $j ] );
		}
		if ( '' === $cite && ( ! $closed || ! $u['italic'] ) ) {
			return null;
		}
		$end = '' !== $cite ? $j : $j - 1;
		$text = implode( ' ', $lines );
		$text = preg_replace( '/^["“‘]\s*|\s*["”’]$/u', '', $text );
		return array(
			'block' => array(
				'k'    => 'quote',
				'html' => self::esc( $text ),
				'cite' => self::esc( $cite ),
			),
			'end'   => $end,
		);
	}

	/**
	 * "– Thomas Jefferson", or a short one-item bullet with a name.
	 *
	 * @param array $u Unit.
	 * @return string
	 */
	private static function attribution( array $u ) {
		if ( 'p' !== $u['u'] || mb_strlen( $u['text'] ) > 60 ) {
			return '';
		}
		if ( preg_match( '/^[-–—]+\s*(\S.*)$/u', $u['text'], $m ) ) {
			return trim( $m[1] );
		}
		if ( $u['list'] && ! $u['list']['ordered'] && ! preg_match( '/[.!?:]$/', $u['text'] ) ) {
			return $u['text'];
		}
		return '';
	}

	/* ----------------------------- Other ------------------------------ */

	/**
	 * Is the text a separator line like "-///-" or "* * *"?
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function is_separator( $text ) {
		return mb_strlen( $text ) <= 40 && 1 === preg_match( '/^[\s\-–—\/\\\\*_~=•·.#+]{3,}$/u', $text ) && preg_match_all( '/[^\s]/u', $text ) >= 3;
	}

	/**
	 * Is this paragraph a caption for the picture before it?
	 *
	 * @param array $u Unit.
	 * @return bool
	 */
	private function is_caption( array $u ) {
		return 'p' === $u['u'] && ! $u['list'] && ! $this->heading_of( $u )
			&& mb_strlen( $u['text'] ) <= 160
			&& ! preg_match( '/[.:]$/', $u['text'] )
			&& ! preg_match( '/^["“‘\-–—]/u', $u['text'] )
			&& ! self::is_separator( $u['text'] );
	}

	/**
	 * Is the text the "In This Month's Issue" title?
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function is_toc_title( $text ) {
		return mb_strlen( $text ) <= 40 && 1 === preg_match( '/^(in\s+)?this\s+(month[\'’]?s\s+|week[\'’]?s\s+)?(issue|edition)\s*:?$|^in\s+this\s+(issue|edition)\s*:?$|^(table\s+of\s+)?contents\s*:?$|^inside\s*(this\s+issue)?\s*:?$/iu', trim( $text ) );
	}

	/* ================================================================== */
	/* Tables                                                              */
	/* ================================================================== */

	/**
	 * Table to blocks. Layout tables (one column, or holding other tables)
	 * are unwrapped into ordinary content; side-by-side tables are split.
	 *
	 * @param array      $table  Table node.
	 * @param array|null $labels Labels for each side-by-side part, from a label row above.
	 * @return array
	 */
	private function table_blocks( array $table, $labels = null ) {
		$grid  = $this->grid( $table );
		$width = $grid['width'];
		$rows  = $grid['rows'];
		if ( ! $rows ) {
			return array();
		}

		// A table used for layout: unwrap.
		if ( $grid['nested'] || 1 === $width || 1 === count( $this->content_columns( $grid ) ) ) {
			// A small title box ("Uniontown Amateur Radio Club Repeaters") is a heading.
			$box = $this->title_box( $grid );
			if ( $box ) {
				return $box;
			}
			$units = array();
			foreach ( $table['rows'] as $row ) {
				foreach ( $row['cells'] as $cell ) {
					if ( 'continue' === $cell['merge'] ) {
						continue;
					}
					$units = array_merge( $units, $this->units( $cell['nodes'] ) );
				}
			}
			return $this->body( $this->join_broken_lines( $units ) );
		}

		$out    = array();
		$groups = $this->column_groups( $grid );
		$after  = $grid['images'] ? array( self::image_block( $grid['images'] ) ) : array();

		// A first row with one cell across the table ("December") is a title.
		$first = $rows[0];
		if ( 1 === count( array_filter( $first, array( __CLASS__, 'filled' ) ) ) && count( $rows ) > 1 ) {
			$only = array_values( array_filter( $first, array( __CLASS__, 'filled' ) ) )[0];
			if ( $only['span'] >= 2 ) {
				$out[] = array(
					'k'    => 'p',
					'html' => '<strong>' . $only['plain'] . '</strong>',
				);
				array_shift( $rows );
			}
		}

		$equal = count( $groups ) >= 2;
		foreach ( $groups as $g ) {
			if ( $g[1] - $g[0] !== $groups[0][1] - $groups[0][0] ) {
				$equal = false;
			}
		}

		if ( $equal ) {
			// Side by side: split into bands at header rows, then into parts.
			$bands = array();
			$band  = null;
			foreach ( $rows as $row ) {
				if ( $this->is_header_row( $row ) || null === $band ) {
					if ( null !== $band ) {
						$bands[] = $band;
					}
					$band = array(
						'head' => $this->is_header_row( $row ) ? $row : null,
						'rows' => $this->is_header_row( $row ) ? array() : array( $row ),
					);
					continue;
				}
				$band['rows'][] = $row;
			}
			if ( null !== $band ) {
				$bands[] = $band;
			}
			foreach ( $bands as $band ) {
				foreach ( $groups as $gi => $g ) {
					$head = $band['head'] ? $this->slice( $band['head'], $g ) : null;
					$body = array();
					foreach ( $band['rows'] as $row ) {
						$cells = $this->slice( $row, $g );
						if ( array_filter( $cells, array( __CLASS__, 'filled' ) ) ) {
							$body[] = $cells;
						}
					}
					if ( ! $body && ( ! $head || ! array_filter( $head, array( __CLASS__, 'filled' ) ) ) ) {
						continue;
					}
					if ( ! $head && $labels && isset( $labels[ $gi ] ) ) {
						$head = array(
							array(
								'html'  => self::esc( $labels[ $gi ] ),
								'plain' => self::esc( $labels[ $gi ] ),
								'span'  => $g[1] - $g[0],
								'bold'  => true,
							),
						);
					}
					$out[] = array(
						'k'    => 'table',
						'head' => $head,
						'body' => $body,
					);
				}
			}
			return array_merge( $out, $after );
		}

		// An ordinary table, without its empty columns.
		$keep = $this->content_columns( $grid );
		$head = null;
		$body = array();
		foreach ( $rows as $n => $row ) {
			$cells = $this->pick_columns( $row, $keep );
			if ( ! array_filter( $cells, array( __CLASS__, 'filled' ) ) ) {
				continue;
			}
			if ( null === $head && ! $body && ( $this->is_header_row( $row ) || ( 0 === $n && isset( $rows[1] ) && $this->is_header_row( $row, 'em' ) && ! $this->is_header_row( $rows[1], 'em' ) ) ) ) {
				$head = $cells;
				continue;
			}
			$body[] = $cells;
		}
		if ( ! $body && ! $head ) {
			return $after;
		}
		$out[] = array(
			'k'    => 'table',
			'head' => $head,
			'body' => $body,
		);
		return array_merge( $out, $after );
	}

	/**
	 * A table as a grid: rows of cells placed at their grid column.
	 *
	 * @param array $table Table node.
	 * @return array Keys rows (each a list of cells with col, span, html, plain, bold), width, nested, images.
	 */
	private function grid( array $table ) {
		$rows   = array();
		$width  = 0;
		$nested = false;
		$images = array();
		foreach ( $table['rows'] as $row ) {
			$col   = 0;
			$cells = array();
			foreach ( $row['cells'] as $cell ) {
				$html  = array();
				$plain = array();
				$bold  = true;
				$em    = true;
				$any   = false;
				foreach ( $cell['nodes'] as $n ) {
					if ( 'table' === $n['type'] ) {
						$nested = true;
						continue;
					}
					foreach ( $this->para_units( $n ) as $p ) {
						$html[]  = $p['html'];
						$plain[] = self::esc( $p['text'] );
						$any     = true;
						$bold    = $bold && $p['bold'];
						$em      = $em && ( $p['bold'] || $p['italic'] );
					}
					$images = array_merge( $images, $this->keep_images( $n['images'] ) );
					if ( $n['boxes'] ) {
						$nested = true;
					}
				}
				$continue = 'continue' === $cell['merge'];
				$cells[]  = array(
					'col'   => $col,
					'span'  => $cell['span'],
					'html'  => $continue ? '' : implode( '<br>', $html ),
					'plain' => $continue ? '' : implode( ' ', $plain ),
					'bold'  => $any && $bold && ! $continue,
					'em'    => $any && $em && ! $continue,
				);
				$col += $cell['span'];
			}
			$width  = max( $width, $col );
			$rows[] = array(
				'cells'  => $cells,
				'header' => $row['header'],
			);
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = $r['cells'];
		}
		// Drop rows with nothing in them.
		$out = array_values(
			array_filter(
				$out,
				function ( $cells ) {
					return (bool) array_filter( $cells, array( __CLASS__, 'filled' ) );
				}
			)
		);
		return array(
			'rows'    => $out,
			'width'   => $width,
			'nested'  => $nested,
			'images'  => $images,
			'headers' => array_map(
				function ( $r ) {
					return $r['header'];
				},
				$rows
			),
		);
	}

	/**
	 * Does a cell have anything in it?
	 *
	 * @param array $cell Cell.
	 * @return bool
	 */
	public static function filled( array $cell ) {
		return '' !== trim( html_entity_decode( strip_tags( str_replace( '<br>', ' ', $cell['html'] ) ), ENT_QUOTES, 'UTF-8' ), " \t\n\r\0\x0B\u{00A0}" );
	}

	/**
	 * Grid columns that have something in them.
	 *
	 * @param array $grid Grid.
	 * @return int[]
	 */
	private function content_columns( array $grid ) {
		$used = array();
		foreach ( $grid['rows'] as $cells ) {
			foreach ( $cells as $c ) {
				if ( self::filled( $c ) ) {
					$used[ $c['col'] ] = true;
				}
			}
		}
		ksort( $used );
		return array_keys( $used );
	}

	/**
	 * Runs of neighboring columns with content, split by empty columns:
	 * array( array( from, to ) ), to not included.
	 *
	 * @param array $grid Grid.
	 * @return array
	 */
	private function column_groups( array $grid ) {
		$covered = array_fill( 0, max( 1, $grid['width'] ), false );
		$filled  = array_fill( 0, max( 1, $grid['width'] ), false );
		foreach ( $grid['rows'] as $cells ) {
			foreach ( $cells as $c ) {
				if ( self::filled( $c ) ) {
					for ( $k = $c['col']; $k < $c['col'] + $c['span'] && $k < $grid['width']; $k++ ) {
						$covered[ $k ] = true;
					}
					if ( 1 === $c['span'] ) {
						$filled[ $c['col'] ] = true;
					}
				}
			}
		}
		$groups = array();
		$start  = null;
		for ( $k = 0; $k <= $grid['width']; $k++ ) {
			$on = $k < $grid['width'] && ( $filled[ $k ] || $covered[ $k ] );
			if ( $on && null === $start ) {
				$start = $k;
			} elseif ( ! $on && null !== $start ) {
				$groups[] = array( $start, $k );
				$start    = null;
			}
		}
		return $groups;
	}

	/**
	 * Cells of a row within columns [from, to).
	 *
	 * @param array $row Cells.
	 * @param array $g   array( from, to ).
	 * @return array
	 */
	private function slice( array $row, array $g ) {
		$out = array();
		foreach ( $row as $c ) {
			if ( $c['col'] >= $g[0] && $c['col'] < $g[1] ) {
				$c['span'] = min( $c['span'], $g[1] - $c['col'] );
				$out[]     = $c;
			}
		}
		return $out;
	}

	/**
	 * Cells of a row in the kept columns.
	 *
	 * @param array $row  Cells.
	 * @param array $keep Kept column numbers.
	 * @return array
	 */
	private function pick_columns( array $row, array $keep ) {
		$out = array();
		foreach ( $row as $c ) {
			$span = 0;
			for ( $k = $c['col']; $k < $c['col'] + $c['span']; $k++ ) {
				if ( in_array( $k, $keep, true ) ) {
					++$span;
				}
			}
			if ( $span ) {
				$c['span'] = $span;
				$out[]     = $c;
			}
		}
		return $out;
	}

	/**
	 * Is the row a header (every filled cell bold, or marked as a header row)?
	 *
	 * @param array  $row Cells.
	 * @param string $key 'bold', or 'em' for bold or italic.
	 * @return bool
	 */
	private function is_header_row( array $row, $key = 'bold' ) {
		$filled = array_filter( $row, array( __CLASS__, 'filled' ) );
		if ( count( $filled ) < 2 ) {
			return false;
		}
		foreach ( $filled as $c ) {
			if ( empty( $c[ $key ] ) || mb_strlen( $c['plain'] ) > 60 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Labels in a one-row table, without empty cells.
	 *
	 * @param array $table Table node.
	 * @return string[]
	 */
	private function row_labels( array $table ) {
		$grid = $this->grid( $table );
		if ( 1 !== count( $grid['rows'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $grid['rows'][0] as $c ) {
			if ( self::filled( $c ) ) {
				$label = trim( html_entity_decode( $c['plain'], ENT_QUOTES, 'UTF-8' ) );
				if ( mb_strlen( $label ) > 40 ) {
					return array();
				}
				$out[] = $label;
			}
		}
		return $out;
	}

	/**
	 * A one-cell table with a few short lines: a heading, with any lines
	 * after the second as a paragraph.
	 *
	 * @param array $grid Grid.
	 * @return array|null Blocks.
	 */
	private function title_box( array $grid ) {
		if ( $grid['nested'] || $grid['images'] || 1 !== count( $grid['rows'] ) || 1 !== count( array_filter( $grid['rows'][0], array( __CLASS__, 'filled' ) ) ) ) {
			return null;
		}
		$cell  = array_values( array_filter( $grid['rows'][0], array( __CLASS__, 'filled' ) ) )[0];
		$lines = array_values( array_filter( array_map( 'trim', explode( '<br>', $cell['html'] ) ) ) );
		if ( count( $lines ) > 3 ) {
			return null;
		}
		$plain = array();
		foreach ( $lines as $line ) {
			$t = trim( html_entity_decode( strip_tags( $line ), ENT_QUOTES, 'UTF-8' ) );
			if ( mb_strlen( $t ) > 80 || preg_match( '/[.!?]$/', $t ) ) {
				return null;
			}
			$plain[] = $t;
		}
		$head = array_slice( $plain, 0, 2 );
		if ( 2 === count( $head ) && mb_strlen( $head[0] . $head[1] ) > 80 ) {
			$head = array( $head[0] );
		}
		$text   = implode( ' – ', $head );
		$text   = self::is_caps( $text ) ? $this->title_case( $text ) : $text;
		$blocks = array(
			array(
				'k'     => 'h',
				'level' => 3,
				'text'  => $text,
				'id'    => $this->anchor( $text ),
			),
		);
		$rest = array_slice( $plain, count( $head ) );
		if ( $rest ) {
			$blocks[] = array(
				'k'    => 'p',
				'html' => implode( '<br>', array_map( array( __CLASS__, 'esc' ), $rest ) ),
			);
		}
		return $blocks;
	}

	/* ================================================================== */
	/* Block helpers                                                       */
	/* ================================================================== */

	/**
	 * Picture or gallery block.
	 *
	 * @param array  $imgs    Pictures.
	 * @param string $caption Caption (plain text).
	 * @return array
	 */
	private static function image_block( array $imgs, $caption = '' ) {
		if ( 1 === count( $imgs ) ) {
			$img = $imgs[0];
			if ( '' === $img['alt'] && '' !== $caption ) {
				$img['alt'] = $caption;
			}
			return array(
				'k'       => 'image',
				'img'     => $img,
				'caption' => $caption,
			);
		}
		return array(
			'k'    => 'gallery',
			'imgs' => $imgs,
		);
	}

	/**
	 * A "By Name" line.
	 *
	 * @param string $name Name.
	 * @return array
	 */
	private static function byline_block( $name ) {
		$name = preg_replace( '/^by\s+/i', '', trim( $name ) );
		if ( preg_match( '#^(https?://|www\.)\S+$#i', $name ) ) {
			$url = preg_match( '#^https?://#i', $name ) ? $name : 'https://' . $name;
			return array(
				'k'     => 'p',
				'html'  => 'Source: <a href="' . self::esc_url( $url ) . '">' . self::esc( $name ) . '</a>',
				'class' => 'w3pie-nl-byline',
			);
		}
		return array(
			'k'     => 'p',
			'html'  => 'By ' . self::esc( $name ),
			'class' => 'w3pie-nl-byline',
		);
	}

	/**
	 * A list block from list paragraphs (with nesting by level).
	 *
	 * @param array $items Units.
	 * @return array
	 */
	private static function list_block( array $items ) {
		$base  = min(
			array_map(
				function ( $u ) {
					return $u['list']['level'];
				},
				$items
			)
		);
		$root  = array(
			'k'       => 'list',
			'ordered' => $items[0]['list']['ordered'],
			'items'   => array(),
		);
		$stack = array( &$root );
		$levels = array( $base );
		foreach ( $items as $u ) {
			$level = max( $base, $u['list']['level'] );
			while ( count( $levels ) > 1 && $level < end( $levels ) ) {
				array_pop( $stack );
				array_pop( $levels );
			}
			$top = &$stack[ count( $stack ) - 1 ];
			if ( $level > end( $levels ) && $top['items'] ) {
				$last  = count( $top['items'] ) - 1;
				$child = array(
					'k'       => 'list',
					'ordered' => $u['list']['ordered'],
					'items'   => array(),
				);
				$top['items'][ $last ]['children'] = $child;
				$stack[]                           = &$top['items'][ $last ]['children'];
				$levels[]                          = $level;
				unset( $top );
				$top = &$stack[ count( $stack ) - 1 ];
			}
			$top['items'][] = array(
				'html'     => $u['html'],
				'children' => null,
			);
			unset( $top );
		}
		return $root;
	}

	/**
	 * Small tables in a row, each headed by a month ("January", "April",
	 * "July", "February" ...) because the page had them side by side, are
	 * put in calendar order.
	 *
	 * @param array $blocks Blocks.
	 * @return array
	 */
	private static function sort_month_tables( array $blocks ) {
		$out = array();
		$run = array();
		$flush = function () use ( &$out, &$run ) {
			$months = array_column( $run, 'month' );
			if ( count( $run ) >= 3 && count( array_unique( $months ) ) === count( $months ) ) {
				usort(
					$run,
					function ( $a, $b ) {
						return $a['month'] - $b['month'];
					}
				);
			}
			foreach ( $run as $r ) {
				$out[] = $r['block'];
			}
			$run = array();
		};
		foreach ( $blocks as $b ) {
			$month = 'table' === $b['k'] ? self::table_month( $b ) : 0;
			if ( $month ) {
				$run[] = array(
					'block' => $b,
					'month' => $month,
				);
				continue;
			}
			$flush();
			$out[] = $b;
		}
		$flush();
		return $out;
	}

	/**
	 * The month a table is headed by, 1-12, or 0.
	 *
	 * @param array $b Table block.
	 * @return int
	 */
	private static function table_month( array $b ) {
		if ( empty( $b['head'] ) ) {
			return 0;
		}
		foreach ( $b['head'] as $c ) {
			$t = strtolower( trim( html_entity_decode( strip_tags( $c['plain'] ), ENT_QUOTES, 'UTF-8' ) ) );
			$i = array_search( $t, self::MONTHS, true );
			if ( false !== $i ) {
				return $i + 1;
			}
		}
		return 0;
	}

	/**
	 * The first picture in the blocks.
	 *
	 * @param array $blocks Blocks.
	 * @return array|null
	 */
	private static function first_image( array $blocks ) {
		foreach ( $blocks as $b ) {
			if ( 'image' === $b['k'] ) {
				return $b['img'];
			}
			if ( 'gallery' === $b['k'] ) {
				return $b['imgs'][0];
			}
		}
		return null;
	}

	/* ================================================================== */
	/* Inline text                                                         */
	/* ================================================================== */

	/**
	 * Plain text of runs, tidied.
	 *
	 * @param array $runs Runs.
	 * @return string
	 */
	private static function runs_text( array $runs ) {
		$text = '';
		foreach ( $runs as $r ) {
			$text .= isset( $r['br'] ) ? ' ' : ( ! empty( $r['caps'] ) ? mb_strtoupper( $r['t'] ) : $r['t'] );
		}
		return self::tidy( $text );
	}

	/**
	 * Collapse spaces, drop invisible characters, trim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function tidy( $text ) {
		$text = preg_replace( '/[\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', (string) $text );
		$text = preg_replace( '/[\s\x{00A0}\x{2002}-\x{200A}\x{3000}]+/u', ' ', $text );
		return trim( $text );
	}

	/**
	 * HTML for runs: bold, italic, superscript, links. Underline is left out
	 * (on a web page it looks like a link).
	 *
	 * @param array $runs Runs.
	 * @return string
	 */
	private function runs_html( array $runs ) {
		// Merge runs into spans of the same formatting first.
		$spans = array();
		foreach ( $runs as $r ) {
			if ( isset( $r['br'] ) ) {
				$spans[] = array( 'br' => true );
				continue;
			}
			$t    = ! empty( $r['caps'] ) ? mb_strtoupper( $r['t'] ) : $r['t'];
			$href = self::clean_href( $r['href'] );
			$key  = ( $r['b'] ? 'b' : '' ) . ( $r['i'] ? 'i' : '' ) . ( $r['sup'] ? '^' : '' ) . ( $r['sub'] ? '_' : '' ) . '|' . $href;
			$last = count( $spans ) - 1;
			if ( $last >= 0 && isset( $spans[ $last ]['key'] ) && $spans[ $last ]['key'] === $key ) {
				$spans[ $last ]['t'] .= $t;
				continue;
			}
			$spans[] = array(
				'key'  => $key,
				't'    => $t,
				'b'    => $r['b'],
				'i'    => $r['i'],
				'sup'  => $r['sup'],
				'sub'  => $r['sub'],
				'href' => $href,
			);
		}

		$html = '';
		foreach ( $spans as $s ) {
			if ( isset( $s['br'] ) ) {
				$html .= "\x01";
				continue;
			}
			$t = preg_replace( '/[\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $s['t'] );
			$t = preg_replace( '/[\s\x{00A0}\x{2002}-\x{200A}\x{3000}]+/u', ' ', $t );
			if ( '' === $t ) {
				continue;
			}
			// Keep spaces outside the formatting tags.
			preg_match( '/^( ?)(.*?)( ?)$/su', $t, $m );
			$inner = '' === $s['href'] ? self::autolink( $m[2] ) : self::underscores( self::esc( $m[2] ) );
			if ( '' === $m[2] ) {
				$html .= ' ';
				continue;
			}
			if ( '' !== $s['href'] ) {
				if ( 0 === strpos( $s['href'], 'mailto:' ) ) {
					$email = substr( $s['href'], 7 );
					$inner = self::esc( $m[2] ) === self::esc( $email ) ? self::hide_email( $email ) : $inner;
					$inner = '<a href="mailto:' . self::hide_email( $email ) . '">' . $inner . '</a>';
				} else {
					$inner = '<a href="' . self::esc_url( $s['href'] ) . '">' . $inner . '</a>';
				}
			}
			if ( $s['sup'] ) {
				$inner = '<sup>' . $inner . '</sup>';
			} elseif ( $s['sub'] ) {
				$inner = '<sub>' . $inner . '</sub>';
			}
			if ( $s['i'] ) {
				$inner = '<em>' . $inner . '</em>';
			}
			if ( $s['b'] ) {
				$inner = '<strong>' . $inner . '</strong>';
			}
			$html .= $m[1] . $inner . $m[3];
		}
		// Neighboring tags of the same kind: </strong> <strong> becomes a space.
		$html = preg_replace( '#</(strong|em)>( ?)<\1>#', '$2', $html );
		$html = preg_replace( '/ {2,}/', ' ', $html );
		$html = trim( $html );
		$html = preg_replace( "/\s*\x01\s*/", '<br>', $html );
		$html = preg_replace( '#^(<br>)+|(<br>)+$#', '', $html );
		return trim( $html );
	}

	/**
	 * Escape text, turning email addresses and web addresses in it into links.
	 *
	 * @param string $text Text.
	 * @return string HTML.
	 */
	private static function autolink( $text ) {
		$parts = preg_split( '/([A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}|\b(?:https?:\/\/|www\.)[^\s<>"]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( $parts as $k => $part ) {
			if ( 0 === $k % 2 ) {
				$html .= self::underscores( self::esc( $part ) );
				continue;
			}
			if ( false !== strpos( $part, '@' ) && ! preg_match( '#^(https?://|www\.)#i', $part ) ) {
				$html .= '<a href="mailto:' . self::hide_email( $part ) . '">' . self::hide_email( $part ) . '</a>';
				continue;
			}
			// Leave closing punctuation outside the link.
			preg_match( '/^(.*?)([.,;:!?)\]]*)$/u', $part, $m );
			$href  = self::clean_href( $m[1] );
			$html .= '' !== $href ? '<a href="' . self::esc_url( $href ) . '">' . self::esc( $m[1] ) . '</a>' . self::esc( $m[2] ) : self::esc( $part );
		}
		return $html;
	}

	/**
	 * Long runs of underscores (fill-in blanks on a printed form) would push
	 * a phone screen wide, so they're shortened.
	 *
	 * @param string $html Escaped text.
	 * @return string
	 */
	private static function underscores( $html ) {
		return preg_replace( '/_{13,}/', str_repeat( '_', 12 ), $html );
	}

	/**
	 * A safe link address: http(s) and mailto only.
	 *
	 * @param string $href Address.
	 * @return string
	 */
	public static function clean_href( $href ) {
		$href = trim( (string) $href );
		if ( '' === $href ) {
			return '';
		}
		if ( preg_match( '/^www\./i', $href ) ) {
			$href = 'http://' . $href;
		}
		if ( preg_match( '/^mailto:\s*([^?\s]+@[^?\s]+)/i', $href, $m ) ) {
			return 'mailto:' . $m[1];
		}
		if ( preg_match( '#^https?://[^\s<>"]+$#i', $href ) ) {
			return $href;
		}
		return '';
	}

	/**
	 * An email address encoded so spam robots don't read it (WordPress's
	 * antispambot() when there is one).
	 *
	 * @param string $email Address.
	 * @return string
	 */
	private static function hide_email( $email ) {
		if ( function_exists( 'antispambot' ) ) {
			return antispambot( $email );
		}
		return self::esc_attr( $email );
	}

	/**
	 * Escape text for HTML.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function esc( $text ) {
		return htmlspecialchars( (string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escape text for an HTML attribute.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escape a link address for HTML.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function esc_url( $url ) {
		if ( function_exists( 'esc_url' ) ) {
			return esc_url( $url );
		}
		return self::esc_attr( $url );
	}

	/**
	 * Letters for comparing headings with the table of contents.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function norm( $text ) {
		return preg_replace( '/[^a-z0-9]+/', '', strtolower( self::ascii( $text ) ) );
	}

	/**
	 * Text without accents and curly quotes.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function ascii( $text ) {
		if ( function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		} elseif ( function_exists( 'iconv' ) ) {
			$conv = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $conv ) {
				$text = $conv;
			}
		}
		return str_replace( array( '’', '‘', '“', '”' ), array( "'", "'", '"', '"' ), $text );
	}

	/**
	 * Shorten to a length at a word, with an ellipsis.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function shorten( $text, $max ) {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max - 1 );
		$sp  = mb_strrpos( $cut, ' ' );
		if ( false !== $sp && $sp > $max / 2 ) {
			$cut = mb_substr( $cut, 0, $sp );
		}
		return rtrim( $cut, ' ,;:' ) . '…';
	}

	/* ================================================================== */
	/* Rendering                                                           */
	/* ================================================================== */

	/**
	 * Block markup for one block.
	 *
	 * @param array    $b         Block.
	 * @param callable $picture   Picture resolver.
	 * @param string   $toc_title Table of contents heading.
	 * @return string
	 */
	private function render_block( array $b, callable $picture, $toc_title ) {
		switch ( $b['k'] ) {
			case 'p':
				$class = isset( $b['class'] ) ? $b['class'] : '';
				if ( '' !== $class ) {
					return '<!-- wp:paragraph {"className":"' . $class . '"} -->' . "\n" . '<p class="' . $class . '">' . $b['html'] . "</p>\n<!-- /wp:paragraph -->";
				}
				return "<!-- wp:paragraph -->\n<p>" . $b['html'] . "</p>\n<!-- /wp:paragraph -->";

			case 'h':
				$attrs = 2 === $b['level'] ? '' : ' {"level":' . (int) $b['level'] . '}';
				return '<!-- wp:heading' . $attrs . " -->\n<h" . (int) $b['level'] . ' class="wp-block-heading" id="' . self::esc( $b['id'] ) . '">' . self::esc( $b['text'] ) . '</h' . (int) $b['level'] . ">\n<!-- /wp:heading -->";

			case 'toc':
				if ( empty( $b['items'] ) ) {
					return '';
				}
				$list = array(
					'k'       => 'list',
					'ordered' => false,
					'items'   => array(),
				);
				foreach ( $b['items'] as $item ) {
					$list['items'][] = array(
						'html'     => '<a href="#' . self::esc_attr( $item['id'] ) . '">' . self::esc( $item['text'] ) . '</a>',
						'children' => null,
					);
				}
				return "<!-- wp:heading -->\n" . '<h2 class="wp-block-heading" id="in-this-issue">' . self::esc( $toc_title ) . "</h2>\n<!-- /wp:heading -->\n\n" . $this->render_list( $list, 'w3pie-nl-toc' );

			case 'list':
				return $this->render_list( $b );

			case 'quote':
				$cite = '' !== $b['cite'] ? '<cite>' . $b['cite'] . '</cite>' : '';
				return "<!-- wp:quote -->\n" . '<blockquote class="wp-block-quote">' . "<!-- wp:paragraph -->\n<p>" . $b['html'] . "</p>\n<!-- /wp:paragraph -->" . $cite . "</blockquote>\n<!-- /wp:quote -->";

			case 'sep':
				return "<!-- wp:separator -->\n" . '<hr class="wp-block-separator has-alpha-channel-opacity"/>' . "\n<!-- /wp:separator -->";

			case 'image':
				$pic = $picture( $b['img'] );
				if ( ! $pic ) {
					return '';
				}
				return $this->render_image( $pic, $b['caption'], true );

			case 'gallery':
				$inner = array();
				foreach ( $b['imgs'] as $img ) {
					$pic = $picture( $img );
					if ( $pic ) {
						$inner[] = $this->render_image( $pic, '', false );
					}
				}
				if ( ! $inner ) {
					return '';
				}
				if ( 1 === count( $inner ) ) {
					return $this->render_image( $picture( $b['imgs'][0] ), '', true );
				}
				return '<!-- wp:gallery {"linkTo":"none","imageCrop":false} -->' . "\n" . '<figure class="wp-block-gallery has-nested-images columns-default">' . implode( "\n\n", $inner ) . "</figure>\n<!-- /wp:gallery -->";

			case 'table':
				return $this->render_table( $b );
		}
		return '';
	}

	/**
	 * Image block markup.
	 *
	 * @param array  $pic     Resolved picture: id, url, size, alt.
	 * @param string $caption Caption.
	 * @param bool   $center  A picture on its own (not in a gallery).
	 * @return string
	 */
	private function render_image( array $pic, $caption, $center ) {
		$attrs = array();
		if ( ! empty( $pic['id'] ) ) {
			$attrs[] = '"id":' . (int) $pic['id'];
		}
		$size = isset( $pic['size'] ) && '' !== $pic['size'] ? preg_replace( '/[^a-z0-9_-]/', '', $pic['size'] ) : 'large';
		$attrs[] = '"sizeSlug":"' . $size . '"';
		$attrs[] = '"linkDestination":"none"';
		// No "align":"center": themes such as ColorMag turn a centered figure into a
		// shrink-to-fit table, and a picture with no width then collapses to a sliver.
		// A plain figure fills the column; the stylesheet centers it and its caption.
		if ( $center ) {
			$attrs[] = '"className":"w3pie-nl-picture"';
		}
		$class = 'wp-block-image size-' . $size . ( $center ? ' w3pie-nl-picture' : '' );
		$img   = '<img src="' . self::esc_url( $pic['url'] ) . '" alt="' . self::esc_attr( isset( $pic['alt'] ) ? $pic['alt'] : '' ) . '"' . ( ! empty( $pic['id'] ) ? ' class="wp-image-' . (int) $pic['id'] . '"' : '' ) . '/>';
		$cap   = '' !== $caption ? '<figcaption class="wp-element-caption">' . self::esc( $caption ) . '</figcaption>' : '';
		return '<!-- wp:image {' . implode( ',', $attrs ) . "} -->\n" . '<figure class="' . $class . '">' . $img . $cap . "</figure>\n<!-- /wp:image -->";
	}

	/**
	 * List block markup.
	 *
	 * @param array  $b     List block.
	 * @param string $class Extra class name.
	 * @return string
	 */
	private function render_list( array $b, $class = '' ) {
		$attrs = array();
		if ( $b['ordered'] ) {
			$attrs[] = '"ordered":true';
		}
		if ( '' !== $class ) {
			$attrs[] = '"className":"' . $class . '"';
		}
		$tag   = $b['ordered'] ? 'ol' : 'ul';
		$items = '';
		foreach ( $b['items'] as $item ) {
			$child  = $item['children'] ? $this->render_list( $item['children'] ) : '';
			$items .= "<!-- wp:list-item -->\n<li>" . $item['html'] . $child . "</li>\n<!-- /wp:list-item -->";
		}
		return '<!-- wp:list' . ( $attrs ? ' {' . implode( ',', $attrs ) . '}' : '' ) . " -->\n<" . $tag . ' class="wp-block-list' . ( '' !== $class ? ' ' . $class : '' ) . '">' . $items . '</' . $tag . ">\n<!-- /wp:list -->";
	}

	/**
	 * Table block markup.
	 *
	 * @param array $b Table block.
	 * @return string
	 */
	private function render_table( array $b ) {
		$html = '';
		if ( $b['head'] ) {
			$html .= '<thead><tr>' . $this->cells( $b['head'], 'th' ) . '</tr></thead>';
		}
		$html .= '<tbody>';
		foreach ( $b['body'] as $row ) {
			$html .= '<tr>' . $this->cells( $row, 'td' ) . '</tr>';
		}
		$html .= '</tbody>';
		return '<!-- wp:table {"hasFixedLayout":false,"className":"w3pie-nl-table"} -->' . "\n" . '<figure class="wp-block-table w3pie-nl-table"><table>' . $html . "</table></figure>\n<!-- /wp:table -->";
	}

	/**
	 * Table cells.
	 *
	 * @param array  $cells Cells.
	 * @param string $tag   th or td.
	 * @return string
	 */
	private function cells( array $cells, $tag ) {
		$out = '';
		foreach ( $cells as $c ) {
			$html = 'th' === $tag ? $c['plain'] : $c['html'];
			$out .= '<' . $tag . ( $c['span'] > 1 ? ' colspan="' . (int) $c['span'] . '"' : '' ) . '>' . $html . '</' . $tag . '>';
		}
		return $out;
	}
}
