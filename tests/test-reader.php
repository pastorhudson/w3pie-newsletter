<?php
/**
 * Docx_Reader: what it reads from a Word file.
 */

use W3PIE\Newsletter\Docx_Reader;

return array(

	'runs keep bold, italic and superscript, and join runs with the same formatting' => function () {
		$nodes = Doc::read( Doc::p( array( Doc::r( 'Hello ', 'b' ), Doc::r( 'world', 'b' ), Doc::r( ' 9' ), Doc::r( 'th', '^' ) ) ) );
		T::same( 1, count( $nodes ), 'one paragraph' );
		$runs = $nodes[0]['runs'];
		T::same( 'Hello world', $runs[0]['t'], 'joined bold runs' );
		T::ok( $runs[0]['b'] && ! $runs[0]['i'], 'bold' );
		T::same( 'th', $runs[2]['t'], 'superscript text' );
		T::ok( $runs[2]['sup'], 'superscript' );
	},

	'links from relationships and from HYPERLINK fields' => function () {
		$body  = Doc::p( '<w:hyperlink r:id="link1">' . Doc::r( 'the net' ) . '</w:hyperlink>' );
		$body .= Doc::p(
			'<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> HYPERLINK "https://example.org/x" </w:instrText></w:r>'
			. '<w:r><w:fldChar w:fldCharType="separate"/></w:r>' . Doc::r( 'field link' ) . '<w:r><w:fldChar w:fldCharType="end"/></w:r>' . Doc::r( ' after' )
		);
		$nodes = Doc::read( $body );
		T::same( 'https://w3pie.org/net', $nodes[0]['runs'][0]['href'], 'relationship link' );
		T::same( 'field link', $nodes[1]['runs'][0]['t'], 'field result text, not its instruction' );
		T::same( 'https://example.org/x', $nodes[1]['runs'][0]['href'], 'field link address' );
		T::same( '', $nodes[1]['runs'][1]['href'], 'text after the field is not a link' );
	},

	'lists: bullets, numbers and levels' => function () {
		$nodes = Doc::read( Doc::li( 'one' ) . Doc::li( 'two', 1 ) . Doc::ol( 'first' ) . Doc::p( 'plain' ) );
		T::same( false, $nodes[0]['list']['ordered'], 'bullet' );
		T::same( 1, $nodes[1]['list']['level'], 'level' );
		T::same( true, $nodes[2]['list']['ordered'], 'numbered' );
		T::same( null, $nodes[3]['list'], 'not a list' );
	},

	'heading styles give an outline level and the style\'s bold' => function () {
		$nodes = Doc::read( Doc::p( 'Big', array( 'style' => 'Heading1' ) ) . Doc::p( 'Small', array( 'style' => 'Heading2' ) ) );
		T::same( 1, $nodes[0]['outline'], 'Heading 1' );
		T::same( true, $nodes[0]['runs'][0]['b'], 'bold from the style' );
		T::same( 2, $nodes[1]['outline'], 'Heading 2' );
	},

	'tables keep merged cells' => function () {
		$nodes = Doc::read( Doc::table( array( array( array( 'xml' => Doc::p( 'Wide' ), 'span' => 2 ) ), array( 'a', 'b' ) ) ) );
		T::same( 'table', $nodes[0]['type'], 'a table' );
		T::same( 2, $nodes[0]['rows'][0]['cells'][0]['span'], 'span' );
		T::same( 2, count( $nodes[0]['rows'][1]['cells'] ), 'two cells' );
	},

	'pictures with size and description; Word\'s automatic descriptions are dropped' => function () {
		$nodes = Doc::read( Doc::p( array( Doc::pic( 'img1', 300, 200, 'Antenna at the park' ), Doc::pic( 'img2', 100, 100, 'Logo Description automatically generated' ) ) ) );
		$imgs  = $nodes[0]['images'];
		T::same( 2, count( $imgs ), 'two pictures' );
		T::same( 'word/media/image1.png', $imgs[0]['path'], 'path in the file' );
		T::same( 300 * 9525, $imgs[0]['cx'], 'width' );
		T::same( 'Antenna at the park', $imgs[0]['alt'], 'description' );
		T::same( '', $imgs[1]['alt'], 'automatic description dropped' );
	},

	'a text box is read once, not again from its older copy' => function () {
		$nodes = Doc::read( Doc::p( Doc::textbox( Doc::p( 'Inside the box' ) ) ) );
		T::same( 1, count( $nodes[0]['boxes'] ), 'one box' );
		T::same( 'Inside the box', $nodes[0]['boxes'][0][0]['runs'][0]['t'], 'box text' );
	},

	'line breaks and tabs' => function () {
		$nodes = Doc::read( Doc::p( '<w:r><w:t>a</w:t><w:br/><w:t>b</w:t><w:tab/><w:t>c</w:t></w:r>' ) );
		$runs  = $nodes[0]['runs'];
		T::same( 'a', $runs[0]['t'], 'before the break' );
		T::ok( ! empty( $runs[1]['br'] ), 'break' );
		T::same( 'b c', $runs[2]['t'], 'tab as a space' );
	},

	'a file that isn\'t a Word document is refused' => function () {
		$file = tempnam( sys_get_temp_dir(), 'w3pienl' );
		file_put_contents( $file, 'not a zip' );
		$threw = false;
		try {
			( new Docx_Reader() )->read( $file );
		} catch ( RuntimeException $e ) {
			$threw = true;
		}
		unlink( $file );
		T::ok( $threw, 'refused' );
	},

	'paths inside the file' => function () {
		T::same( 'word/media/a.png', Docx_Reader::join_path( 'word', 'media/a.png' ), 'relative' );
		T::same( 'media/a.png', Docx_Reader::join_path( 'word', '../media/a.png' ), 'up a folder' );
		T::same( 'word/x.png', Docx_Reader::join_path( 'word', '/word/x.png' ), 'absolute' );
	},
);
