<?php
/**
 * Converter: how a newsletter's Word file becomes post blocks.
 */

use W3PIE\Newsletter\Converter;

/** Blocks of one kind. */
function w3pie_nl_kind( array $blocks, $kind ) {
	return array_values(
		array_filter(
			$blocks,
			function ( $b ) use ( $kind ) {
				return $b['k'] === $kind;
			}
		)
	);
}

/** A small newsletter front page. */
function w3pie_nl_front() {
	return Doc::bi( 'W3PIE NEWSLETTER' )
		. Doc::bold( 'DECEMBER 2026' )
		. Doc::bold( 'Highlighting some of the many things going on in the club' )
		. Doc::p( array( Doc::pic( 'img1', 150, 150 ), Doc::pic( 'img2', 150, 150 ) ) )
		. Doc::bold( 'In This Month’s Issue:' )
		. Doc::bold( 'President’s Message' )
		. Doc::bold( '2026 Calendar' )
		. Doc::bold( 'Dues are Due' );
}

return array(

	'front page: title, month, intro line, logos, featured picture and excerpt' => function () {
		$news = Doc::convert( w3pie_nl_front() . Doc::bold( 'PRESIDENT’S MESSAGE – Bunny Horvath, WA3NGA' ) . Doc::p( 'Hello all.' ) . Doc::bold( 'DUES ARE DUE' ) . Doc::p( 'Pay up.' ) );
		T::same( 'W3PIE Newsletter – December 2026', $news['title'], 'title' );
		T::same( array( 2026, 12 ), array( $news['year'], $news['month'] ), 'month' );
		T::same( true, $news['dated'], 'month came from the file' );
		T::same( array( 'Highlighting some of the many things going on in the club' ), $news['intro'], 'intro' );
		T::same( 'word/media/image1.png', $news['featured']['path'], 'first logo is the featured picture' );
		T::same( 'Highlighting some of the many things going on in the club. In this issue: President’s Message, Dues Are Due', $news['excerpt'], 'excerpt' );
		$images = w3pie_nl_kind( $news['blocks'], 'image' );
		T::same( 'word/media/image2.png', $images[0]['img']['path'], 'the other logo stays at the top' );
	},

	'the Word contents list is replaced by links to the headings found' => function () {
		$news = Doc::convert( w3pie_nl_front() . Doc::bold( 'PRESIDENT’S MESSAGE' ) . Doc::p( 'x' ) . Doc::bold( '2026 Calendar – Eugene Wilburn, KC3QWK' ) . Doc::p( 'y' ) );
		$toc  = w3pie_nl_kind( $news['blocks'], 'toc' );
		T::same( 1, count( $toc ), 'one contents list' );
		T::same( array( 'President’s Message', '2026 Calendar' ), array_column( $toc[0]['items'], 'text' ), 'entries' );
		T::same( array( 'president-s-message', '2026-calendar' ), array_column( $toc[0]['items'], 'id' ), 'anchors' );
		$paras = array_column( w3pie_nl_kind( $news['blocks'], 'p' ), 'html' );
		T::ok( ! in_array( '<strong>Dues are Due</strong>', $paras, true ), 'old contents lines are gone' );
	},

	'headings: capitals, bylines with call signs, Word heading styles' => function () {
		$blocks = Doc::blocks(
			Doc::bold( 'HOT FLORIDA POTA ACTIVATIONS! – Randy Garletts NR5N' ) . Doc::p( 'a' )
			. Doc::bold( '2027 Calendar – Eugene Wilburn, KC3QWK' ) . Doc::p( 'b' )
			. Doc::p( 'Road Trips', array( 'style' => 'Heading1' ) ) . Doc::p( 'c' )
			. Doc::p( 'The Plan', array( 'style' => 'Heading2' ) ) . Doc::p( 'd' )
		);
		$h = w3pie_nl_kind( $blocks, 'h' );
		T::same( array( 'Hot Florida POTA Activations!', '2027 Calendar', 'Road Trips', 'The Plan' ), array_column( $h, 'text' ), 'heading text' );
		T::same( array( 2, 2, 2, 3 ), array_column( $h, 'level' ), 'levels' );
		$bylines = array_values( array_filter( w3pie_nl_kind( $blocks, 'p' ), function ( $b ) { return isset( $b['class'] ) && 'w3pie-nl-byline' === $b['class']; } ) );
		T::same( array( 'By Randy Garletts NR5N', 'By Eugene Wilburn, KC3QWK' ), array_column( $bylines, 'html' ), 'bylines' );
	},

	'not headings: bold sentences, spaced-out letters, form lines' => function () {
		$blocks = Doc::blocks(
			Doc::bold( 'Winter Field Day will take place during the last full weekend in January, as always.' )
			. Doc::bold( 'P L E A S E   P R I N T' )
			. Doc::bold( 'First Name: ______________________' )
		);
		T::same( 0, count( w3pie_nl_kind( $blocks, 'h' ) ), 'no headings' );
	},

	'a heading over two lines, and a byline on the next line' => function () {
		$blocks = Doc::blocks( Doc::bold( 'MY AMATEUR RADIO YEAR:' ) . Doc::bold( 'SERVICE & STATION BUILDING IN 2026' ) . Doc::bold( '- Richard “Mac” McKinney, NI3N' ) . Doc::p( 'Text.' ) );
		T::same( 'h', $blocks[0]['k'], 'heading' );
		T::same( 'My Amateur Radio Year: Service & Station Building in 2026', $blocks[0]['text'], 'joined heading' );
		T::same( 'By Richard “Mac” McKinney, NI3N', $blocks[1]['html'], 'byline' );
		T::same( 'Text.', $blocks[2]['html'], 'text' );
	},

	'a byline as a one-item bullet' => function () {
		$blocks = Doc::blocks( Doc::bold( 'BRUCE BIGAM, KA3YGL, NOW A SILENT KEY' ) . Doc::li( 'Herb Shaffer, KA3WSO', 0, 'b' ) . Doc::p( 'Text.' ) );
		T::same( 'Bruce Bigam, KA3YGL, Now a Silent Key', $blocks[0]['text'], 'heading' );
		T::same( 'By Herb Shaffer, KA3WSO', $blocks[1]['html'], 'byline' );
	},

	'title case keeps call signs, numbers and acronyms' => function () {
		$c = new Converter();
		T::same( 'Swap-a-Thon Recap', $c->title_case( 'SWAP-A-THON RECAP' ), 'hyphens' );
		T::same( 'What Drives Someone to Operate CW QRP?', $c->title_case( 'WHAT DRIVES SOMEONE TO OPERATE CW QRP?' ), 'acronyms' );
		T::same( 'President’s Message', $c->title_case( 'PRESIDENT’S MESSAGE' ), 'apostrophe' );
		T::same( 'Items Wanted for Our Vintage Radio Museum', $c->title_case( 'ITEMS WANTED FOR OUR VINTAGE RADIO MUSEUM' ), 'small words' );
		T::same( 'Winter Field Day 2027 at W3PIE', $c->title_case( 'WINTER FIELD DAY 2027 AT W3PIE' ), 'numbers and call signs' );
		$custom = new Converter( array( 'acronyms' => 'ABC' ) );
		T::same( 'The ABC Net', $custom->title_case( 'THE ABC NET' ), 'own list' );
	},

	'quotes with a "– Name" line or a one-item bullet' => function () {
		$blocks = Doc::blocks(
			Doc::bi( '“There are no great people in this world,' ) . Doc::bi( 'only great challenges.”' ) . Doc::li( 'William Halsey', 0, 'bi' )
			. Doc::bi( '“What you do makes a difference,' ) . Doc::bi( '- Jane Goodall' )
			. Doc::p( '“Quoted words” he said, and then went on talking for a while about the antenna.' )
		);
		$q = w3pie_nl_kind( $blocks, 'quote' );
		T::same( 2, count( $q ), 'two quotes' );
		T::same( 'There are no great people in this world, only great challenges.', $q[0]['html'], 'quote text without the marks' );
		T::same( 'William Halsey', $q[0]['cite'], 'name from a bullet' );
		T::same( 'Jane Goodall', $q[1]['cite'], 'name from a dash line' );
		T::same( 1, count( w3pie_nl_kind( $blocks, 'p' ) ), 'a sentence starting with a quote stays a paragraph' );
	},

	'separators' => function () {
		T::ok( Converter::is_separator( '-///-' ), '-///-' );
		T::ok( Converter::is_separator( '* * *' ), '* * *' );
		T::ok( ! Converter::is_separator( '--' ), 'two dashes' );
		$blocks = Doc::blocks( Doc::p( 'one' ) . Doc::p( '-///-' ) . Doc::p( 'two' ) );
		T::same( array( 'p', 'sep', 'p' ), array_column( $blocks, 'k' ), 'separator block' );
	},

	'lines pasted from a PDF are joined back into paragraphs' => function () {
		$blocks = Doc::blocks(
			Doc::p( 'Amateur radio has kept me busy in 2026, both on the air and behind the scenes. From' )
			. Doc::p( 'reaching milestones as an ARRL Volunteer Examiner to expanding my work.' )
			. Doc::p( 'In July, I participated in my 100th session as an ARRL Volunteer Examiner, followed by my session on' )
			. Doc::p( 'November 8, 2026. These sessions provide opportunities.' )
			. Doc::p( 'Visit to DX Engineering in Talmadge, OH and possibly the K3LR superstation' )
			. Doc::p( 'Visit to the Radio Telescope in Green Bank, WV' )
		);
		$html = array_column( $blocks, 'html' );
		T::same( 4, count( $html ), 'four paragraphs' );
		T::same( 'Amateur radio has kept me busy in 2026, both on the air and behind the scenes. From reaching milestones as an ARRL Volunteer Examiner to expanding my work.', $html[0], 'joined at a lower-case start' );
		T::ok( false !== strpos( $html[1], 'session on November 8' ), 'joined after a small word' );
		T::same( 'Visit to the Radio Telescope in Green Bank, WV', $html[3], 'separate lines stay separate' );
	},

	'an empty line inside a paragraph splits it' => function () {
		$blocks = Doc::blocks( Doc::p( '<w:r><w:t>Icom IC-2300H, like new in the box, mobile radio for sale. $175</w:t><w:br/><w:br/><w:t>(2) Yaesu handhelds</w:t></w:r>' ) );
		T::same( 2, count( $blocks ), 'two paragraphs' );
	},

	'pictures: captions, galleries, and what is left out' => function () {
		$news = Doc::convert(
			Doc::p( array( Doc::pic( 'img1', 400, 300 ) ) ) . Doc::p( 'KX2 Setup at Anastasia State Park' )
			. Doc::p( array( Doc::pic( 'img2', 300, 200 ), Doc::pic( 'img3', 300, 200 ) ) )
			. Doc::p( array( Doc::pic( 'img3', 30, 30 ) ) )
			. Doc::p( array( Doc::pic( 'emf1', 100, 100 ) ) )
		);
		$b = $news['blocks'];
		$img = w3pie_nl_kind( $b, 'image' );
		T::same( 'KX2 Setup at Anastasia State Park', $img[0]['caption'], 'caption' );
		T::same( 'KX2 Setup at Anastasia State Park', $img[0]['img']['alt'], 'caption as the description' );
		T::same( 1, count( w3pie_nl_kind( $b, 'gallery' ) ), 'gallery' );
		T::same( 1, count( $img ), 'tiny and EMF pictures left out' );
		T::same( 1, count( $news['notes'] ), 'a note about the EMF picture' );
	},

	'side-by-side calendar tables are split per month' => function () {
		$rows   = array(
			array( Doc::bold( 'Day' ), Doc::bold( 'January' ), '', Doc::bold( 'Day' ), Doc::bold( 'February' ) ),
			array( '1', 'New Years Day', '', '4', 'Meeting' ),
			array( '7', 'Meeting', '', '', '' ),
			array( Doc::bold( 'Day' ), Doc::bold( 'March' ), '', Doc::bold( 'Day' ), Doc::bold( 'April' ) ),
			array( '4', 'Meeting', '', '1', 'Meeting' ),
		);
		$rows   = array_map(
			function ( $r ) {
				return array_map(
					function ( $c ) {
						return 0 === strpos( $c, '<w:p' ) ? array( 'xml' => $c ) : $c;
					},
					$r
				);
			},
			$rows
		);
		$blocks = Doc::blocks( Doc::table( $rows ) );
		$t      = w3pie_nl_kind( $blocks, 'table' );
		T::same( 4, count( $t ), 'four tables' );
		T::same( 'January', $t[0]['head'][1]['plain'], 'first month' );
		T::same( 'February', $t[1]['head'][1]['plain'], 'second month' );
		T::same( 2, count( $t[0]['body'] ), 'January rows' );
		T::same( 1, count( $t[1]['body'] ), 'empty rows left out of February' );
	},

	'a label row over a side-by-side table heads each part, in calendar order' => function () {
		$labels = Doc::table( array( array( 'January', '', 'April', '', 'July' ) ) );
		$data   = Doc::table(
			array(
				array( '1', 'Steve W3SJB', '', '2', 'Eugene KC3QWK', '', '2', 'Howard KC3VJQ' ),
				array( '8', 'Randy NR5N', '', '9', 'Doug KC3QWL', '', '9', 'Mark KC3TME' ),
			)
		);
		$labels2 = Doc::table( array( array( 'February', '', 'May', '', 'August' ) ) );
		$data2   = Doc::table( array( array( '5', 'Eugene KC3QWK', '', '7', 'Howard KC3VJQ', '', '6', 'Terry KC3YKM' ) ) );
		$t       = w3pie_nl_kind( Doc::blocks( $labels . $data . $labels2 . $data2 ), 'table' );
		T::same( 6, count( $t ), 'six tables' );
		T::same( array( 'January', 'February', 'April', 'May', 'July', 'August' ), array_map( function ( $x ) { return $x['head'][0]['plain']; }, $t ), 'calendar order' );
		T::same( 2, $t[0]['head'][0]['span'], 'label across both columns' );
	},

	'layout tables are unwrapped; a one-cell title box is a heading' => function () {
		$inner  = Doc::table( array( array( 'K1USN Slow Speed Test', '0000Z-0100Z, Monday' ), array( 'ARS Spartan Sprint', '0100Z-0300Z' ) ) );
		$blocks = Doc::blocks(
			Doc::table( array( array( array( 'xml' => Doc::bold( 'Weekly Contests' ) . $inner ), '' ) ) )
			. Doc::table( array( array( array( 'xml' => Doc::p( 'W3PIE Uniontown Amateur Radio Club' ) . Doc::p( '2026 Weekly Net Schedule' ) . Doc::p( 'Effective: 01/01/26' ) ) ) ) )
		);
		T::same( array( 'p', 'table', 'h', 'p' ), array_column( $blocks, 'k' ), 'unwrapped' );
		T::same( 'W3PIE Uniontown Amateur Radio Club – 2026 Weekly Net Schedule', $blocks[2]['text'], 'title box heading' );
		T::same( 3, $blocks[2]['level'], 'level 3' );
	},

	'table headers: bold or italic first rows; a title row across the table' => function () {
		$italic = Doc::table(
			array(
				array( array( 'xml' => Doc::p( array( Doc::r( 'Location', 'i' ) ) ) ), array( 'xml' => Doc::p( array( Doc::r( 'Output', 'i' ) ) ) ) ),
				array( 'Summit Mt Hopwood', '147.045' ),
			)
		);
		$titled = Doc::table(
			array(
				array( array( 'xml' => Doc::bold( 'December' ), 'span' => 2 ), array( 'xml' => '<w:p/>', 'span' => 2 ) ),
				array( '2026 Dec05', '2026 Dec15', 'Juan Fernandez Is', 'XR0Z' ),
			)
		);
		$blocks = Doc::blocks( $italic . $titled );
		$t      = w3pie_nl_kind( $blocks, 'table' );
		T::same( 'Location', $t[0]['head'][0]['plain'], 'italic header' );
		T::same( 1, count( $t[0]['body'] ), 'one row' );
		T::same( '<strong>December</strong>', $blocks[1]['html'], 'title row before the table' );
		T::same( null, $t[1]['head'], 'no header row' );
	},

	'links: email and web addresses, unsafe links dropped, long blanks shortened' => function () {
		$blocks = Doc::blocks(
			Doc::p( 'Questions: email KC3QWK@gmail.com or see www.ng3k.com/Misc/adxo.html.' )
			. Doc::p( '<w:hyperlink r:id="bad1">' . Doc::r( 'click' ) . '</w:hyperlink>' )
			. Doc::p( '<w:hyperlink r:id="mail1">' . Doc::r( 'kc3qwk@example.com' ) . '</w:hyperlink>' )
			. Doc::p( 'Name: ' . str_repeat( '_', 40 ) )
		);
		T::same( 'Questions: email <a href="mailto:KC3QWK@gmail.com">KC3QWK@gmail.com</a> or see <a href="http://www.ng3k.com/Misc/adxo.html">www.ng3k.com/Misc/adxo.html</a>.', $blocks[0]['html'], 'addresses linked' );
		T::same( 'click', $blocks[1]['html'], 'javascript link dropped' );
		T::same( '<a href="mailto:kc3qwk@example.com">kc3qwk@example.com</a>', $blocks[2]['html'], 'mail link' );
		T::same( 'Name: ' . str_repeat( '_', 12 ), $blocks[3]['html'], 'blank shortened' );
	},

	'lists, with nesting' => function () {
		$blocks = Doc::blocks( Doc::li( 'Kenwood TS-570D' ) . Doc::li( 'with microphone', 1 ) . Doc::li( 'MFJ-259 Analyzer' ) . Doc::ol( 'First' ) );
		$l      = w3pie_nl_kind( $blocks, 'list' );
		T::same( 1, count( $l ), 'one list (numbered item joins the bullets)' );
		T::same( 'Kenwood TS-570D', $l[0]['items'][0]['html'], 'item' );
		T::same( 'with microphone', $l[0]['items'][0]['children']['items'][0]['html'], 'nested item' );
		T::same( 'MFJ-259 Analyzer', $l[0]['items'][1]['html'], 'back to the top level' );
	},

	'block markup' => function () {
		$html = Doc::html(
			w3pie_nl_front()
			. Doc::bold( 'PRESIDENT’S MESSAGE – Bunny Horvath, WA3NGA' ) . Doc::p( array( Doc::r( 'Dues are ' ), Doc::r( 'due', 'b' ), Doc::r( ' on the 9' ), Doc::r( 'th', '^' ) ) )
			. Doc::bold( 'DUES ARE DUE' ) . Doc::li( 'One' ) . Doc::li( 'Two', 1 )
			. Doc::bi( '“Keep going.”' ) . Doc::bi( '– Thomas Edison' )
			. Doc::p( '-///-' ) . Doc::p( 'More.' )
			. Doc::p( array( Doc::pic( 'img3', 400, 300 ) ) ) . Doc::p( 'KX2 at the park' )
			. Doc::table( array( array( array( 'xml' => Doc::bold( 'Model' ) ), array( 'xml' => Doc::bold( 'Description' ) ) ), array( 'AC-1', 'Transmitter' ) ) )
		);
		T::ok( false !== strpos( $html, "<!-- wp:paragraph {\"className\":\"w3pie-nl-intro\"} -->\n<p class=\"w3pie-nl-intro\">Highlighting some of the many things going on in the club</p>\n<!-- /wp:paragraph -->" ), 'intro paragraph' );
		T::ok( false !== strpos( $html, "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\" id=\"in-this-issue\">In This Issue</h2>\n<!-- /wp:heading -->" ), 'contents heading' );
		T::ok( false !== strpos( $html, '<!-- wp:list {"className":"w3pie-nl-toc"} -->' ), 'contents list' );
		T::ok( false !== strpos( $html, '<li><a href="#president-s-message">President’s Message</a></li>' ), 'contents link' );
		T::ok( false !== strpos( $html, "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\" id=\"president-s-message\">President’s Message</h2>\n<!-- /wp:heading -->" ), 'heading' );
		T::ok( false !== strpos( $html, "<p class=\"w3pie-nl-byline\">By Bunny Horvath, WA3NGA</p>" ), 'byline' );
		T::ok( false !== strpos( $html, '<p>Dues are <strong>due</strong> on the 9<sup>th</sup></p>' ), 'inline formatting' );
		T::ok( false !== strpos( $html, "<li>One<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Two</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list --></li>" ), 'nested list' );
		T::ok( false !== strpos( $html, "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Keep going.</p>\n<!-- /wp:paragraph --><cite>Thomas Edison</cite></blockquote>\n<!-- /wp:quote -->" ), 'quote' );
		T::ok( false !== strpos( $html, "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->" ), 'separator' );
		T::ok( false !== strpos( $html, "<!-- wp:image {\"id\":7,\"sizeSlug\":\"large\",\"linkDestination\":\"none\",\"className\":\"w3pie-nl-picture\"} -->\n<figure class=\"wp-block-image size-large w3pie-nl-picture\"><img src=\"https://example.test/image3.png\" alt=\"KX2 at the park\" class=\"wp-image-7\"/><figcaption class=\"wp-element-caption\">KX2 at the park</figcaption></figure>\n<!-- /wp:image -->" ), 'image with caption' );
		T::ok( false === strpos( $html, 'aligncenter' ), 'pictures are not centered with aligncenter (it collapses them in ColorMag)' );
		T::ok( false !== strpos( $html, "<!-- wp:table {\"hasFixedLayout\":false,\"className\":\"w3pie-nl-table\"} -->\n<figure class=\"wp-block-table w3pie-nl-table\"><table><thead><tr><th>Model</th><th>Description</th></tr></thead><tbody><tr><td>AC-1</td><td>Transmitter</td></tr></tbody></table></figure>\n<!-- /wp:table -->" ), 'table' );
		T::ok( false === strpos( $html, 'image1.png' ), 'the featured logo isn\'t repeated in the post' );
	},

	'a file without a date uses the month given' => function () {
		$news = ( new Converter() )->convert( Doc::read( Doc::bold( 'CLUB NEWS' ) . Doc::p( 'Hi.' ) ), array( 'year' => 2027, 'month' => 1 ) );
		T::same( 'W3PIE Newsletter – January 2027', $news['title'], 'title' );
		T::same( false, $news['dated'], 'not from the file' );
	},
);
