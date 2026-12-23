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
| `redoc` | 3.4.2 | MIT | Rebilly, Inc. and Redocly, Inc. | The readable API manual at `/api/docs/` | https://redocly.com/redoc |
| `maxmind-db/reader` | 1.13.1 | Apache-2.0 | MaxMind, Inc. | Reads the GeoLite2 country database to work out a visitor's country | https://github.com/maxmind/MaxMind-DB-Reader-php |
| GeoLite2-Country | 2026 (downloaded) | MaxMind's own GeoLite2 licence (accepted by decision D-155) | MaxMind, Inc. | The country data behind the visitor-country figures; downloaded by `scripts/fetch-geoip.sh`, never committed | https://www.maxmind.com |
| `dompurify` | 3.4.17 | Apache-2.0 (also offered under MPL-2.0; Apache-2.0 is the one taken) | Cure53 and other contributors | Inside the Swagger UI bundle, to clean text before it is shown | https://github.com/cure53/DOMPurify |
| `react` | 18.3.1 | MIT | Meta Platforms, Inc. and affiliates | Inside the Swagger UI bundle | https://react.dev |
| `react` | 19.2.8 | MIT | Meta Platforms, Inc. and affiliates | Inside the Redoc bundle (with react-dom) | https://react.dev |
| `core-js` | 3.40.0 | MIT | Denis Pushkarev | Inside the Swagger UI bundle | https://github.com/zloirock/core-js |
| `autolinker` | 3.16.2 | MIT | Gregory Jacobs | Inside the Swagger UI bundle | https://github.com/gregjacobs/Autolinker.js |
| `flexsearch` | 0.8.212 | Apache-2.0 | Nextapps GmbH | Inside the Redoc bundle, for the manual's search box | https://github.com/nextapps-de/flexsearch |
| `punycode` | 2.3.1 | MIT | Mathias Bynens | Inside the Redoc bundle | https://github.com/mathiasbynens/punycode.js |
| `scheduler` | 0.27.0 | MIT | Meta Platforms, Inc. and affiliates | Inside the Redoc bundle. Part of React. | https://github.com/facebook/react |
| `react-router` | 8.5.3 | MIT | React Training LLC, Remix Software Inc. and Shopify Inc. | Inside the Redoc bundle. Page addresses. | https://github.com/remix-run/react-router |
| `styled-components` | 6.5.3 | MIT | Glen Maddern and Maximilian Stoiber | Inside the Redoc bundle. Styling. | https://styled-components.com |
| `stylis` | 4.3.6 | MIT | Sultan Tarimo | Inside the Redoc bundle. Styling, inside styled-components. | https://github.com/thysultan/stylis |
| `@redocly/openapi-core` | 2.97.0 | MIT | Redocly Inc. (the package carries no licence file) | Inside the Redoc bundle. Reading the specification. | https://github.com/Redocly/redocly-cli |
| `@redocly/config` | 0.92.0 | MIT | Redocly Inc. | Inside the Redoc bundle. Settings. | https://www.npmjs.com/package/@redocly/config |
| `@redocly/theme` | 0.74.0-next.0 | MIT | Redocly Inc. | Inside the Redoc bundle. Screen parts. | https://www.npmjs.com/package/@redocly/theme |
| `@redocly/markdoc` | 0.7.4 | MIT | Stripe, Inc. | Inside the Redoc bundle. Turns the descriptions into page text. | https://github.com/Redocly/markdoc |
| `@redocly/redoc-opentelemetry` | 0.8.0 | MIT | Redocly Inc. | Inside the Redoc bundle. Usage reports, which init.js switches off. | https://www.npmjs.com/package/@redocly/redoc-opentelemetry |
| `ulid` | 3.0.2 | MIT | Alizain Feerasta | Inside the Redoc bundle. Used by the usage reports. | https://github.com/ulid/javascript |
| `@redocly/allof-merge` | 0.6.14 | MIT | Damir Yusipov | Inside the Redoc bundle. Combines schemas. | https://www.npmjs.com/package/@redocly/allof-merge |
| `json-crawl` | 0.5.3 | MIT | Damir Yusipov | Inside the Redoc bundle. Used to combine schemas. | https://github.com/udamir/json-crawl |
| `jotai` | 2.20.2 | MIT | Poimandres | Inside the Redoc bundle. Keeps the state of the screen. | https://github.com/pmndrs/jotai |
| `jotai-family` | 1.1.0 | MIT | Poimandres | Inside the Redoc bundle. Keeps the state of the screen. | https://github.com/jotaijs/jotai-family |
| `json-pointer` | 0.6.2 | MIT | Manuel Stofer | Inside the Redoc bundle. Follows links inside the specification. | https://github.com/manuelstofer/json-pointer |
| `foreach` | 2.0.6 | MIT | Manuel Stofer | Inside the Redoc bundle. Used by json-pointer. | https://github.com/manuelstofer/foreach |
| `openapi-sampler` | 1.8.0 | MIT | Roman Hotsiy | Inside the Redoc bundle. Makes the examples. | https://github.com/Redocly/openapi-sampler |
| `js-yaml` | 5.4.3 | MIT | Vitaly Puzrin | Inside the Redoc bundle. Reads the specification file. | https://github.com/nodeca/js-yaml |
| `fast-xml-parser` | 5.12.1 | MIT | Amit Kumar Gupta | Inside the Redoc bundle. Writes XML examples. | https://github.com/NaturalIntelligence/fast-xml-parser |
| `fast-xml-builder` | 1.3.2 | MIT | Natural Intelligence | Inside the Redoc bundle. Writes XML examples. | https://github.com/NaturalIntelligence/fast-xml-builder |
| `path-expression-matcher` | 1.6.2 | MIT | Natural Intelligence (the licence file names no holder) | Inside the Redoc bundle. Used to write XML examples. | https://www.npmjs.com/package/path-expression-matcher |
| `xml-naming` | 0.3.1 | MIT | Natural Intelligence | Inside the Redoc bundle. Used to write XML examples. | https://www.npmjs.com/package/xml-naming |
| `graphql` | 16.14.2 | MIT | GraphQL Contributors | Inside the Redoc bundle. GraphQL descriptions (not used by ours). | https://github.com/graphql/graphql-js |
| `protobufjs` | 7.6.6 | BSD-3-Clause | Daniel Wirtz | Inside the Redoc bundle. gRPC descriptions (not used by ours), with its own @protobufjs helpers. | https://github.com/protobufjs/protobuf.js |
| `long` | 5.3.2 | Apache-2.0 | Daniel Wirtz and the long.js Authors | Inside the Redoc bundle. Used by protobufjs. | https://github.com/dcodeIO/long.js |
| `path-browserify` | 1.0.1 | MIT | James Halliday | Inside the Redoc bundle. Joins file paths. | https://github.com/browserify/path-browserify |
| `slugify` | 1.6.9 | MIT | Simeon Velichkov | Inside the Redoc bundle. Makes the page addresses of headings. | https://github.com/simov/slugify |
| `web-vitals` | 6.2.1 | Apache-2.0 | Google LLC | Inside the Redoc bundle. Times the page for the usage reports. | https://github.com/GoogleChrome/web-vitals |
| `@tanstack/highlight` | 0.0.10 | MIT | Tanner Linsley | Inside the Redoc bundle. Colours the code examples. | https://github.com/TanStack/highlight |

How these holders were found: Bootstrap, Chart.js and Font Awesome from the
notice at the top of their own files in this repository; Redoc from its licence
file; the MaxMind reader from the Apache-2.0 licence in this repository (the
text carries no holder name, so MaxMind, Inc. comes from the package's own
published details); Meta Platforms and Redocly from notices inside the Redoc
bundle. Most of the other libraries inside the Redoc bundle are named from the
licence file in each one's published npm package (read on 23 December 2026).
The holders of Swagger UI, DOMPurify, core-js, autolinker, flexsearch,
punycode, long and web-vitals come from each project's public page or bundle
notice and were not checked against a licence file. The list of what is inside
the Redoc bundle was made by looking for each library in the bundle, so a very
small helper could still be missing.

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
the library. None of the Apache-2.0 libraries (Swagger UI, DOMPurify, flexsearch, long,
web-vitals and the MaxMind reader) has a NOTICE file in this repository.
