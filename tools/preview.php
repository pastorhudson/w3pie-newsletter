<?php
/**
 * Converts a newsletter .docx without WordPress, to see what the import will
 * make.
 *
 *   php tools/preview.php "Newsletter.docx" out-folder
 *
 * Writes out-folder/index.html (a page you can open in a browser), the
 * pictures beside it, and out-folder/post-content.html (the block markup the
 * import saves as the post's content).
 *
 * @package W3PIE_Newsletter
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( $argc < 3 ) {
	fwrite( STDERR, "usage: php tools/preview.php FILE.docx OUTDIR\n" );
	exit( 2 );
}

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-docx-reader.php';
require dirname( __DIR__ ) . '/includes/class-converter.php';

use W3PIE\Newsletter\Converter;
use W3PIE\Newsletter\Docx_Reader;

$file = $argv[1];
$out  = rtrim( $argv[2], '/' );
if ( ! is_dir( $out ) && ! mkdir( $out, 0777, true ) ) {
	fwrite( STDERR, "Can't make $out\n" );
	exit( 1 );
}

$reader    = new Docx_Reader();
$nodes     = $reader->read( $file );
$converter = new Converter();
$news      = $converter->convert( $nodes );

$written = array();
$picture = function ( array $img ) use ( $reader, $out, &$written ) {
	$name = 'img-' . basename( $img['path'] );
	if ( ! isset( $written[ $name ] ) ) {
		$bytes = $reader->file_bytes( $img['path'] );
		if ( null === $bytes ) {
			return null;
		}
		file_put_contents( $out . '/' . $name, $bytes );
		$written[ $name ] = true;
	}
	return array(
		'id'   => 0,
		'url'  => $name,
		'size' => 'large',
		'alt'  => $img['alt'],
	);
};

$content = $converter->render( $news['blocks'], $picture );
file_put_contents( $out . '/post-content.html', $content );

$featured = '';
if ( $news['featured'] ) {
	$pic      = $picture( $news['featured'] );
	$featured = $pic ? '<img class="featured" src="' . htmlspecialchars( $pic['url'] ) . '" alt="">' : '';
}

// The block comments don't show on the page.
$body = preg_replace( '/<!-- \/?wp:[^>]*-->\n?/', '', $content );
$css  = file_get_contents( dirname( __DIR__ ) . '/assets/css/newsletter.css' );

$page = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
	. '<title>' . htmlspecialchars( $news['title'] ) . '</title>'
	. '<meta name="description" content="' . htmlspecialchars( $news['excerpt'] ) . '">'
	. '<style>
body{margin:0;background:#f4f4f4;color:#333;font:17px/1.65 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
.preview-bar{background:#289dcc;color:#fff;padding:10px 16px;font-size:14px}
article{max-width:760px;margin:0 auto;background:#fff;padding:20px 20px 40px}
h1{font-size:30px;line-height:1.25;margin:.4em 0 .6em;color:#222}
h2{font-size:24px;line-height:1.3;margin:1.8em 0 .5em;color:#222;scroll-margin-top:12px}
h3{font-size:20px;margin:1.5em 0 .5em}
a{color:#207daf}
img{max-width:100%;height:auto}
.featured{display:block;margin:0 auto 12px;max-width:180px}
figure{margin:1.2em 0}
.aligncenter{text-align:center}.aligncenter img{display:inline-block}
figcaption{font-size:14px;color:#666;text-align:center;margin-top:6px}
.wp-block-gallery{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;align-items:flex-start}
.wp-block-gallery figure{margin:0;flex:1 1 calc(50% - 8px);max-width:calc(50% - 4px)}
.wp-block-table{overflow-x:auto}
.wp-block-table table{border-collapse:collapse;width:100%}
.wp-block-table td,.wp-block-table th{border:1px solid #ddd;padding:.4em .6em;text-align:left;vertical-align:top}
.wp-block-quote{border-left:4px solid #289dcc;margin:1.5em 0;padding:.2em 1em;font-style:italic}
.wp-block-quote cite{display:block;font-style:normal;font-size:15px;color:#666}
.wp-block-quote cite:before{content:"– "}
hr{border:0;border-top:1px solid #ddd;margin:2em auto;width:40%}
</style><style>' . $css . '</style></head><body>'
	. '<div class="preview-bar">Preview of the post the import makes (draft). Excerpt: ' . htmlspecialchars( $news['excerpt'] ) . '</div>'
	. '<article>' . $featured . '<h1>' . htmlspecialchars( $news['title'] ) . '</h1>' . $body . '</article></body></html>';
file_put_contents( $out . '/index.html', $page );

$reader->close();
echo $news['title'], "\n", count( $news['blocks'] ), " blocks, ", count( $news['headings'] ), " sections, ", count( $written ), " pictures\n";
foreach ( $news['notes'] as $note ) {
	echo 'Note: ', $note, "\n";
}
