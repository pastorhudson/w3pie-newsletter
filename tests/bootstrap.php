<?php
/**
 * Loads the plugin's WordPress-free classes for the tests, plus a helper
 * that builds small Word files.
 */

define( 'ABSPATH', __DIR__ . '/' );

require dirname( __DIR__ ) . '/includes/class-docx-reader.php';
require dirname( __DIR__ ) . '/includes/class-converter.php';
require dirname( __DIR__ ) . '/includes/class-updater.php';
require dirname( __DIR__ ) . '/includes/class-settings.php';

use W3PIE\Newsletter\Converter;
use W3PIE\Newsletter\Docx_Reader;

/**
 * Word XML helpers.
 */
final class Doc {

	/** @var string[] Temporary files to delete at the end. */
	public static $temp = array();

	/**
	 * A run.
	 *
	 * @param string $text Text.
	 * @param string $fmt  Letters: b bold, i italic, u underline, ^ superscript.
	 * @return string
	 */
	public static function r( $text, $fmt = '' ) {
		$props = '';
		if ( false !== strpos( $fmt, 'b' ) ) {
			$props .= '<w:b/>';
		}
		if ( false !== strpos( $fmt, 'i' ) ) {
			$props .= '<w:i/>';
		}
		if ( false !== strpos( $fmt, 'u' ) ) {
			$props .= '<w:u w:val="single"/>';
		}
		if ( false !== strpos( $fmt, '^' ) ) {
			$props .= '<w:vertAlign w:val="superscript"/>';
		}
		return '<w:r>' . ( $props ? '<w:rPr>' . $props . '</w:rPr>' : '' ) . '<w:t xml:space="preserve">' . htmlspecialchars( $text, ENT_XML1 ) . '</w:t></w:r>';
	}

	/**
	 * A paragraph from runs (strings are plain runs).
	 *
	 * @param string|array $runs  Runs, raw XML starting with <w:, or one plain text.
	 * @param array        $props style, num (numId), level.
	 * @return string
	 */
	public static function p( $runs, array $props = array() ) {
		$ppr = '';
		if ( isset( $props['style'] ) ) {
			$ppr .= '<w:pStyle w:val="' . $props['style'] . '"/>';
		}
		if ( isset( $props['num'] ) ) {
			$ppr .= '<w:numPr><w:ilvl w:val="' . ( isset( $props['level'] ) ? (int) $props['level'] : 0 ) . '"/><w:numId w:val="' . (int) $props['num'] . '"/></w:numPr>';
		}
		if ( is_array( $runs ) ) {
			$body = implode( '', $runs );
		} else {
			// Raw run XML, or plain text.
			$body = 0 === strpos( $runs, '<w:' ) ? $runs : self::r( $runs );
		}
		return '<w:p>' . ( $ppr ? '<w:pPr>' . $ppr . '</w:pPr>' : '' ) . $body . '</w:p>';
	}

	/** Bold paragraph. */
	public static function bold( $text ) {
		return self::p( array( self::r( $text, 'b' ) ) );
	}

	/** Bold italic paragraph. */
	public static function bi( $text ) {
		return self::p( array( self::r( $text, 'bi' ) ) );
	}

	/** Bullet list item. */
	public static function li( $text, $level = 0, $fmt = '' ) {
		return self::p( array( self::r( $text, $fmt ) ), array( 'num' => 1, 'level' => $level ) );
	}

	/** Numbered list item. */
	public static function ol( $text ) {
		return self::p( $text, array( 'num' => 2 ) );
	}

	/**
	 * A table from rows of cells. A cell is a string (plain), or an array
	 * with xml (cell content) and span.
	 *
	 * @param array $rows Rows.
	 * @return string
	 */
	public static function table( array $rows ) {
		$width = 0;
		foreach ( $rows as $row ) {
			$w = 0;
			foreach ( $row as $c ) {
				$w += is_array( $c ) && isset( $c['span'] ) ? $c['span'] : 1;
			}
			$width = max( $width, $w );
		}
		$xml = '<w:tbl><w:tblGrid>' . str_repeat( '<w:gridCol w:w="1000"/>', $width ) . '</w:tblGrid>';
		foreach ( $rows as $row ) {
			$xml .= '<w:tr>';
			foreach ( $row as $c ) {
				$span  = is_array( $c ) && isset( $c['span'] ) ? (int) $c['span'] : 1;
				$inner = is_array( $c ) ? $c['xml'] : ( '' === $c ? '<w:p/>' : self::p( $c ) );
				$xml  .= '<w:tc>' . ( $span > 1 ? '<w:tcPr><w:gridSpan w:val="' . $span . '"/></w:tcPr>' : '' ) . $inner . '</w:tc>';
			}
			$xml .= '</w:tr>';
		}
		return $xml . '</w:tbl>';
	}

	/**
	 * An inline picture.
	 *
	 * @param string $rid   Relationship id (img1 = PNG, img2 = PNG, emf1 = EMF).
	 * @param int    $w     Width in pixels.
	 * @param int    $h     Height in pixels.
	 * @param string $descr Description.
	 * @return string
	 */
	public static function pic( $rid, $w = 300, $h = 200, $descr = '' ) {
		$cx = $w * 9525;
		$cy = $h * 9525;
		return '<w:r><w:drawing><wp:inline><wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:docPr id="1" name="Picture 1" descr="' . htmlspecialchars( $descr, ENT_XML1 | ENT_QUOTES ) . '"/>'
			. '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="x"/><pic:cNvPicPr/></pic:nvPicPr>'
			. '<pic:blipFill><a:blip r:embed="' . $rid . '"/></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
	}

	/**
	 * A text box (as current Word saves it: a DrawingML choice and a VML
	 * fallback holding the same text).
	 *
	 * @param string $content Paragraph XML inside the box.
	 * @return string
	 */
	public static function textbox( $content ) {
		return '<w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><wp:anchor><wp:extent cx="100" cy="100"/><wp:docPr id="2" name="Text Box 2"/><a:graphic><a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:txbx><w:txbxContent>'
			. $content . '</w:txbxContent></wps:txbx></wps:wsp></a:graphicData></a:graphic></wp:anchor></w:drawing></mc:Choice>'
			. '<mc:Fallback><w:pict><v:shape><v:textbox><w:txbxContent>' . $content . '</w:txbxContent></v:textbox></v:shape></w:pict></mc:Fallback></mc:AlternateContent></w:r>';
	}

	/**
	 * Build a .docx with this body and return its path.
	 *
	 * @param string $body Body XML.
	 * @return string
	 */
	public static function make( $body ) {
		$file = tempnam( sys_get_temp_dir(), 'w3pienl' ) . '.docx';
		self::$temp[] = $file;
		$zip  = new ZipArchive();
		$zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( '[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>' );
		$zip->addFromString( '_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>' );
		$zip->addFromString(
			'word/_rels/document.xml.rels',
			'<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="link1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://w3pie.org/net" TargetMode="External"/>'
			. '<Relationship Id="mail1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="mailto:kc3qwk@example.com" TargetMode="External"/>'
			. '<Relationship Id="bad1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="javascript:alert(1)" TargetMode="External"/>'
			. '<Relationship Id="img1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/>'
			. '<Relationship Id="img2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image2.png"/>'
			. '<Relationship Id="img3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image3.png"/>'
			. '<Relationship Id="emf1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image4.emf"/>'
			. '</Relationships>'
		);
		$zip->addFromString(
			'word/styles.xml',
			'<?xml version="1.0"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
			. '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
			. '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:pPr><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/></w:rPr></w:style>'
			. '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:pPr><w:outlineLvl w:val="1"/></w:pPr></w:style>'
			. '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:rPr><w:b/></w:rPr></w:style>'
			. '</w:styles>'
		);
		$zip->addFromString(
			'word/numbering.xml',
			'<?xml version="1.0"?><w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
			. '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="bullet"/></w:lvl><w:lvl w:ilvl="1"><w:numFmt w:val="bullet"/></w:lvl></w:abstractNum>'
			. '<w:abstractNum w:abstractNumId="1"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum>'
			. '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>'
			. '</w:numbering>'
		);
		foreach ( array( 'image1.png', 'image2.png', 'image3.png' ) as $k => $name ) {
			$im = imagecreatetruecolor( 20 + $k, 10 );
			ob_start();
			imagepng( $im );
			$zip->addFromString( 'word/media/' . $name, ob_get_clean() );
		}
		$zip->addFromString( 'word/media/image4.emf', 'EMF' );
		$zip->addFromString(
			'word/document.xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
			. ' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
			. ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"'
			. ' xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" xmlns:v="urn:schemas-microsoft-com:vml">'
			. '<w:body>' . $body . '<w:sectPr/></w:body></w:document>'
		);
		$zip->close();
		return $file;
	}

	/**
	 * Read a body with Docx_Reader.
	 *
	 * @param string $body Body XML.
	 * @return array Nodes.
	 */
	public static function read( $body ) {
		$reader = new Docx_Reader();
		$nodes  = $reader->read( self::make( $body ) );
		$reader->close();
		return $nodes;
	}

	/**
	 * Convert a body: the converter's result.
	 *
	 * @param string $body    Body XML.
	 * @param array  $options Converter options.
	 * @return array
	 */
	public static function convert( $body, array $options = array() ) {
		return ( new Converter( $options ) )->convert( self::read( $body ), array( 'year' => 2026, 'month' => 12 ) );
	}

	/**
	 * Convert and render a body to block markup (pictures get fake addresses).
	 *
	 * @param string $body Body XML.
	 * @return string
	 */
	public static function html( $body ) {
		$c    = new Converter();
		$news = $c->convert( self::read( $body ), array( 'year' => 2026, 'month' => 12 ) );
		return $c->render(
			$news['blocks'],
			function ( $img ) {
				return array(
					'id'   => 7,
					'url'  => 'https://example.test/' . basename( $img['path'] ),
					'size' => 'large',
					'alt'  => $img['alt'],
				);
			}
		);
	}

	/**
	 * Blocks of a body, by kind.
	 *
	 * @param string $body Body XML.
	 * @return array
	 */
	public static function blocks( $body ) {
		return self::convert( $body )['blocks'];
	}
}

register_shutdown_function(
	function () {
		foreach ( Doc::$temp as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
			$base = substr( $f, 0, -5 );
			if ( is_file( $base ) ) {
				unlink( $base );
			}
		}
	}
);
