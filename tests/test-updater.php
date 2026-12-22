<?php
/**
 * Updater: reading GitHub's release record.
 */

use W3PIE\Newsletter\Updater;

return array(

	'a release with the plugin zip' => function () {
		$release = Updater::parse_release(
			array(
				'tag_name'     => '2026.12.22',
				'html_url'     => 'https://github.com/pastorhudson/w3pie-newsletter/releases/tag/2026.12.22',
				'published_at' => '2026-12-22T20:00:00Z',
				'body'         => 'Notes',
				'assets'       => array(
					array(
						'name' => 'w3pie-newsletter-2026.12.22.zip',
						'url'  => 'https://api.github.com/repos/pastorhudson/w3pie-newsletter/releases/assets/123',
					),
				),
			)
		);
		T::same( '2026.12.22', $release['version'], 'version' );
		T::same( 'https://api.github.com/repos/pastorhudson/w3pie-newsletter/releases/assets/123', $release['package'], 'package' );
	},

	'files from another repository or plugin are ignored' => function () {
		T::same(
			null,
			Updater::parse_release(
				array(
					'tag_name' => '2026.12.22',
					'assets'   => array(
						array(
							'name' => 'w3pie-games-2026.12.22.zip',
							'url'  => 'https://api.github.com/repos/pastorhudson/w3pie-games/releases/assets/1',
						),
					),
				)
			),
			'games zip'
		);
		T::ok( ! Updater::is_our_asset( 'https://api.github.com/repos/someone/else/releases/assets/1' ), 'other repository' );
		T::same( null, Updater::version_from_tag( 'nightly' ), 'tag that isn\'t a version' );
	},
);
