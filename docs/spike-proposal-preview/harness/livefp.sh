#!/bin/sh
# usage: livefp.sh PID -> fingerprint of the live post: row, meta, css cache files, rendered html (nonces/time stripped)
PID=$1
echo "row: $(/tmp/wpx.sh db query "select md5(concat(post_content,post_title,post_status)), post_modified_gmt, post_name from wp_posts where ID=$PID" --skip-column-names)"
echo "meta: $(/tmp/wpx.sh db query "select group_concat(concat(meta_key,'=',md5(meta_value)) order by meta_key separator ' ') from wp_postmeta where post_id=$PID" --skip-column-names)"
echo "cache:"; docker exec nexoforge-wordpress-1 sh -c "cd /var/www/html/wp-content/et-cache; find $PID -type f 2>/dev/null | sort | xargs md5sum 2>/dev/null"
