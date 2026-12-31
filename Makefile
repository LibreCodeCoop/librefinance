# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

app_name := librefinance
appstore_build_directory := build/artifacts
appstore_package_name := $(appstore_build_directory)/$(app_name).tar.gz
# PHP libraries that run in Nextcloud (composer.lock, without development tools).
appstore_vendor_directory := $(appstore_build_directory)/runtime
# The PDFs use DejaVu Sans only; the other fonts of the library are 5 MB nobody needs.
unused_pdf_fonts := $(appstore_vendor_directory)/vendor/dompdf/dompdf/lib/fonts
appstore_sources := appinfo lib templates l10n img docs LICENSE LICENSES README.md SECURITY.md composer.json REUSE.toml openapi.json openapi-administration.json openapi-full.json

# The shared LibreCode publisher builds the frontend, calls this target,
# then signs, validates and publishes the archive. No release secrets here.
.PHONY: appstore
appstore:
	test -s js/main.js
	test -s js/admin.js
	test -s css/main.css
	test -s css/admin.css
	test -z "$$(git ls-files -- js css)"
	mkdir -p $(appstore_build_directory)
	rm -rf $(appstore_vendor_directory)
	mkdir -p $(appstore_vendor_directory)
	cp composer.json composer.lock $(appstore_vendor_directory)/
	composer install --working-dir=$(appstore_vendor_directory) --no-dev --no-plugins --no-scripts \
		--no-interaction --prefer-dist --no-progress
	find $(unused_pdf_fonts) -type f -name 'DejaVu*' ! -name 'DejaVuSans.*' ! -name 'DejaVuSans-Bold.*' -delete
	git ls-files -z -- $(appstore_sources) > $(appstore_build_directory)/source-files
	tar --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner \
		--mode='u+rwX,go+rX,go-w' --transform='s,^$(appstore_vendor_directory)/vendor,vendor,' \
		--transform='s,^,$(app_name)/,' \
		-czf $(appstore_package_name) --no-recursion --null \
		-T $(appstore_build_directory)/source-files --recursion js css $(appstore_vendor_directory)/vendor
	rm -r $(appstore_build_directory)/source-files $(appstore_vendor_directory)
