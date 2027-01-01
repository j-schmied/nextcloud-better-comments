#!/bin/sh
# Builds the signed package from the last commit:
#   .github/package.sh ~/.nextcloud/certificates/better_comments.key > better_comments.tar.gz
# The container sees the private key, so it has no network and its image is pinned
set -e
key=$(realpath "$1")
cd "$(dirname "$0")/.."
git -c tar.umask=022 archive --prefix=better_comments/ HEAD | docker run --rm -i --network none --entrypoint sh \
	-v "$key":/app.key:ro -v "$PWD/.github/better_comments.crt":/app.crt:ro \
	nextcloud:35-apache@sha256:8c1f902eaa3790823facb734357a6697d606ef483a19a9db2b4999635085cfe1 -ec '
		cp -r /usr/src/nextcloud /tmp/nextcloud
		cd /tmp/nextcloud
		touch config/config.php
		mkdir /tmp/package
		tar -x -C /tmp/package
		php occ integrity:sign-app --privateKey=/app.key --certificate=/app.crt --path=/tmp/package/better_comments >&2
		php occ integrity:check-app better_comments --path=/tmp/package/better_comments >&2
		tar -cz -C /tmp/package better_comments'
