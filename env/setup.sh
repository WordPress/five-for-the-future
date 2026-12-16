#!/bin/bash
#
# Sets up the local wp-env site with sample content: the theme and plugins, permalinks, the pages and a draft pledge.
# Safe to run again; it skips what already exists.

root="$( dirname "$( wp config path )" )"

wp db import "${root}/env/bpmain_bp_xprofile_data.sql"

wp theme activate wporg-5ftf-2024
wp plugin activate wporg-5ftf jetpack gutenberg handbook

wp rewrite structure '/%postname%/'
# Writing .htaccess needs WP-CLI to know the server has mod_rewrite.
WP_CLI_CONFIG_PATH="${root}/env/wp-cli-setup.yml" wp rewrite flush --hard

wp option update blogname "Five for the Future"

wp plugin activate wordpress-importer

wp import "${root}/env/import.wxr" --authors=create

wp option update show_on_front 'page'
wp option update page_on_front "$( wp post list --post_type=page --name=about --field=ID --posts_per_page=1 )"

## Create a sample pledge since you can't do it in the admin.
if [ -z "$( wp post list --post_type=5ftf_pledge --post_status=any --title='Sample Pledge' --field=ID )" ]; then
	wp post create --post_type=5ftf_pledge --post_title="Sample Pledge"
fi
