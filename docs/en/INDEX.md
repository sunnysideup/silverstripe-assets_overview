# how to use:

To use this module, install it and browse to:

 * /admin/assets-overview/ - list of all images OR
 * /admin/reports/show/Sunnysideup-AssetsOverview-Reports-ImagesPerFieldReport - images per field

## Outstanding issues (Silverstripe 6 review)

- composer.json (suggest): inceddy/image-compare and thenakos/compare-images are not installed; src/Api/CompareImages.php / FilesSimilarToMe.php (unused by routes) rely on image comparison - minor.
- src/Control/Fix.php: no route in _config/routes.yml, so the Fix controller is not reachable - minor.
