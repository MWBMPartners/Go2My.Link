# Third-party notices

Go2My.Link uses the open-source libraries and data below. This file says what
each one is, which version, under which licence, who holds the copyright, and
where the site uses it. It is the plain-English list that the licence rules
(B14) ask every repository to keep.

The machine-readable version of this list is
[.github/lint/copied-libraries.json](.github/lint/copied-libraries.json). Two
checks use it. The job "Copied libraries listed" in the Quality workflow
(`php scripts/ci-check-libraries.php files`) **fails** when a copied file is not in the list, or differs from it. The job "Third-party notices and licences" in the Standards workflow
(`php scripts/ci-check-libraries.php licences`) only **warns** when a library there has no licence, has a licence that is not on the
approved list without an owner decision, or is missing from this file. Change
both together.

The licence texts that came with the libraries are kept beside them:
[Apache-2.0 for the MaxMind reader](web/_libraries/maxminddb/LICENSE), the
[Swagger UI licence](web/Go2My.Link/public_html/api/docs/swagger/vendor/swagger-ui.LICENSE.txt)
and the [Redoc licence](web/Go2My.Link/public_html/api/docs/vendor/redoc.LICENSE.txt).

## Libraries and data

| Name | Version | Licence | Copyright holder | Where it is used | Link |
|---|---|---|---|---|---|
| `bootstrap` | 5.3.3 | MIT | The Bootstrap Authors | Page layout and styling on every page; loaded from a CDN with a local copy as the fallback | https://getbootstrap.com |
| `@fortawesome/fontawesome-free` | 6.5.1 | CC-BY-4.0 (icons), OFL-1.1 (font files), MIT (code) | Fonticons, Inc. | The icons on every page; loaded from a CDN with a local copy as the fallback | https://fontawesome.com |
| `chart.js` | 4.4.7 | MIT | Chart.js Contributors | The charts in the dashboard | https://www.chartjs.org |
| `swagger-ui-dist` | 5.36.0 | Apache-2.0 | SmartBear Software Inc. | The interactive API manual at `/api/docs/swagger/` | https://swagger.io/tools/swagger-ui/ |
| `redoc` | 3.3.0 | MIT | Rebilly, Inc. and Redocly, Inc. | The readable API manual at `/api/docs/` | https://redocly.com/redoc |
| `maxmind-db/reader` | 1.13.1 | Apache-2.0 | MaxMind, Inc. | Reads the GeoLite2 country database to work out a visitor's country | https://github.com/maxmind/MaxMind-DB-Reader-php |
| GeoLite2-Country | 2026 (downloaded) | MaxMind's own GeoLite2 licence (accepted by decision D-155) | MaxMind, Inc. | The country data behind the visitor-country figures; downloaded by `scripts/fetch-geoip.sh`, never committed | https://www.maxmind.com |
| `dompurify` | 3.4.17 | Apache-2.0 (also offered under MPL-2.0; Apache-2.0 is the one taken) | Cure53 and other contributors | Inside the Swagger UI and Redoc bundles, to clean text before it is shown | https://github.com/cure53/DOMPurify |
| `react` | 18.3.1 | MIT | Meta Platforms, Inc. and affiliates | Inside the Swagger UI bundle | https://react.dev |
| `react` | 19.2.8 | MIT | Meta Platforms, Inc. and affiliates | Inside the Redoc bundle (with react-dom) | https://react.dev |
| `core-js` | 3.40.0 | MIT | Denis Pushkarev | Inside the Swagger UI bundle | https://github.com/zloirock/core-js |
| `autolinker` | 3.16.2 | MIT | Gregory Jacobs | Inside the Swagger UI bundle | https://github.com/gregjacobs/Autolinker.js |
| `flexsearch` | 0.8.212 | Apache-2.0 | Nextapps GmbH | Inside the Redoc bundle, for the manual's search box | https://github.com/nextapps-de/flexsearch |
| `punycode` | 2.3.1 | MIT | Mathias Bynens | Inside the Redoc bundle | https://github.com/mathiasbynens/punycode.js |

How these holders were found: Bootstrap, Chart.js and Font Awesome from the
notice at the top of their own files in this repository; Redoc from its licence
file; the MaxMind reader from the Apache-2.0 licence in this repository (the
text carries no holder name, so MaxMind, Inc. comes from the package's own
published details); Meta Platforms and Redocly from notices inside the Redoc
bundle. The holders of the other bundled libraries (Swagger UI, DOMPurify,
core-js, autolinker, flexsearch and punycode) come from each project's public
page and were not checked against a file in this repository.

## Credits that the licences ask for

**Font Awesome Free.** Icons are licensed under CC BY 4.0, fonts under SIL OFL
1.1, and code under the MIT Licence. Copyright Fonticons, Inc. Font Awesome
Free 6.5.1 by @fontawesome, https://fontawesome.com. The same line is on the
site's Copyright page.

**MaxMind GeoLite2.** This product includes GeoLite2 data created by MaxMind,
available from https://www.maxmind.com. The same line is on the site's
Copyright page. The GeoLite2 licence and its attribution wording are MaxMind's
own; the wording above is the usual one and was not checked against MaxMind's
current licence text, which is not kept in this repository.

**Apache-2.0 libraries.** The licence asks that any NOTICE file travels with
the library. None of the Apache-2.0 libraries (Swagger UI, DOMPurify, flexsearch and the
MaxMind reader) has a NOTICE file in this repository.
