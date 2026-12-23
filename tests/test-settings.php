<?php
/**
 * Settings helpers that need no WordPress.
 */

use W3PIE\Newsletter\Settings;

return array(

	'tags from the setting' => function () {
		T::same( array( 'news-letter' ), Settings::tag_list( 'news-letter' ), 'one tag' );
		T::same( array( 'news-letter', 'club news' ), Settings::tag_list( ' news-letter, club news ,news-letter,, ' ), 'several, trimmed, once each' );
		T::same( array(), Settings::tag_list( '' ), 'none' );
	},
);
