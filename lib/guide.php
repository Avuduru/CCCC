<?php
// The rating-guide version every new rating is saved under (column guide_version).
// Raise it by one whenever a guide change alters what a rating means, and add a dated
// entry to the changelog on the About page (about.html, then tools/i18n/build_en.py).
// It is set here, never taken from the request, so a client can't claim another version.
// tools/guide_check.py reads it from this file. Included by proxy.php and the work pages.
const GUIDE_VERSION = 3;
