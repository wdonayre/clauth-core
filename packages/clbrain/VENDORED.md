# Vendored CLBrain connectors

Copy of `connectors/php` and `connectors/laravel` (package version 0.3.0) from the CLBrain repo
(wdonayre/clbrain) at CLBrain v0.13.0 (340231b), unchanged except that the packages' own
tests are left out. Installed through Composer path repositories (`composer.json`) until the
packages are on Packagist. Upgrade by copying those two folders again, then
`composer update clbrain/php clbrain/laravel`.

Clauth uses the one-Brain-per-organization form of 0.2.1: config `brain` (`CLBRAIN_BRAIN`) set on
each Brain it builds, so each organization's rows carry its brain and go to that brain's URL with its
own secret. See `laravel/README.md` ("Several brains").
