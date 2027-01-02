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
(with the [licences of everything inside its bundle](web/Go2My.Link/public_html/api/docs/swagger/vendor/swagger-ui-bundle.js.LICENSES.txt))
and the [Redoc licence](web/Go2My.Link/public_html/api/docs/vendor/redoc.LICENSE.txt).

## Libraries and data

| Name | Version | Licence | Copyright holder | Where it is used | Link |
|---|---|---|---|---|---|
| `bootstrap` | 5.3.3 | MIT | The Bootstrap Authors | Page layout and styling on every page; loaded from a CDN with a local copy as the fallback | https://getbootstrap.com |
| `@fortawesome/fontawesome-free` | 6.5.1 | CC-BY-4.0 (icons), OFL-1.1 (font files), MIT (code) | Fonticons, Inc. | The icons on every page; loaded from a CDN with a local copy as the fallback | https://fontawesome.com |
| `chart.js` | 4.4.7 | MIT | Chart.js Contributors | The charts in the dashboard | https://www.chartjs.org |
| `swagger-ui` (also published as `swagger-ui-dist`) | 5.36.0 | Apache-2.0 | SmartBear Software Inc. | The interactive API manual at `/api/docs/swagger/`, built by us with a fixed DOMPurify (D-162) and js-yaml | https://swagger.io/tools/swagger-ui/ |
| `swagger-ui-dist` | 5.36.0 | Apache-2.0 | SmartBear Software Inc. | The same release under its other package name; the stylesheet is its file unchanged | https://www.npmjs.com/package/swagger-ui-dist |
| `redoc` | 3.4.2 | MIT | Rebilly, Inc. and Redocly, Inc. | The readable API manual at `/api/docs/` | https://redocly.com/redoc |
| `maxmind-db/reader` | 1.13.1 | Apache-2.0 | MaxMind, Inc. | Reads the GeoLite2 country database to work out a visitor's country | https://github.com/maxmind/MaxMind-DB-Reader-php |
| GeoLite2-Country | 2026 (downloaded) | MaxMind's own GeoLite2 licence (accepted by decision D-155) | MaxMind, Inc. | The country data behind the visitor-country figures; downloaded by `scripts/fetch-geoip.sh`, never committed | https://www.maxmind.com |
| `react` | 19.2.8 | MIT | Meta Platforms, Inc. and affiliates | Inside the Redoc bundle (with react-dom) | https://react.dev |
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
The holders of Swagger UI, flexsearch,
punycode, long and web-vitals come from each project's public page or bundle
notice and were not checked against a licence file. The list of what is inside
the Redoc bundle was made by looking for each library in the bundle, so a very
small helper could still be missing.

## Inside the Swagger UI bundle

These are packed into `swagger-ui-bundle.js`. Each licence text is in
[swagger-ui-bundle.js.LICENSES.txt](web/Go2My.Link/public_html/api/docs/swagger/vendor/swagger-ui-bundle.js.LICENSES.txt).
The list comes from the build itself, and the holder is the first copyright line
of each package's own licence file.

| Name | Version | Licence | Copyright holder |
|---|---|---|---|
| `@babel/runtime` | 7.29.20 | MIT | Sebastian McKenzie and other contributors |
| `@babel/runtime-corejs3` | 7.29.20 | MIT | Sebastian McKenzie and other contributors |
| `@swagger-api/apidom-ast` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-core` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-error` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-json-schema-2019-09` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-json-schema-2020-12` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-json-schema-draft-4` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-json-schema-draft-6` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-json-schema-draft-7` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-openapi-3-0` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-openapi-3-1` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-ns-openapi-3-2` | 1.16.0 | Apache-2.0 | SmartBear Software Inc |
| `@swagger-api/apidom-reference` | 1.15.0 | Apache-2.0 | SmartBear Software Inc |
| `@swaggerexpert/cookie` | 2.2.0 | Apache-2.0 | Vladimír Gorej |
| `@swaggerexpert/json-pointer` | 2.10.2 | Apache-2.0 | Vladimír Gorej |
| `@tanstack/react-virtual` | 3.14.10 | MIT | Tanner Linsley |
| `@tanstack/virtual-core` | 3.17.8 | MIT | Tanner Linsley |
| `apg-lite` | 1.0.8 | BSD-2-Clause | Lowell D. Thomas |
| `autolinker` | 3.16.2 | MIT | Gregory Jacobs (http://greg-jacobs.com) |
| `available-typed-arrays` | 1.0.7 | MIT | Inspect JS |
| `base64-js` | 1.5.1 | MIT | Jameson Little |
| `buffer` | 6.0.3 | MIT | Feross Aboukhadijeh, and other contributors |
| `call-bind` | 1.0.9 | MIT | Jordan Harband |
| `call-bind-apply-helpers` | 1.0.2 | MIT | Jordan Harband |
| `call-bound` | 1.0.4 | MIT | Jordan Harband |
| `classnames` | 2.5.1 | MIT | Jed Watson |
| `copy-to-clipboard` | 3.3.3 | MIT | sudodoki <smd.deluzion@gmail.com> |
| `core-js-pure` | 3.52.0 | MIT | Denis Pushkarev (zloirock.ru) |
| `css.escape` | 1.5.1 | MIT | Mathias Bynens <https://mathiasbynens.be/> |
| `deepmerge` | 4.3.1 | MIT | James Halliday, Josh Duff, and other contributors |
| `define-data-property` | 1.1.4 | MIT | Jordan Harband |
| `dompurify` | 3.5.2 | Apache-2.0 (also offered under MPL-2.0; Apache-2.0 is the one taken) | Cure53 and other contributors |
| `drange` | 1.1.1 | MIT | David Tudury |
| `dunder-proto` | 1.0.1 | MIT | ECMAScript Shims |
| `es-define-property` | 1.0.1 | MIT | Jordan Harband |
| `es-errors` | 1.3.0 | MIT | Jordan Harband |
| `es-object-atoms` | 1.1.2 | MIT | Jordan Harband |
| `fast-json-patch` | 3.2.0 | MIT | Joachim Wester |
| `fault` | 1.0.4 | MIT | Titus Wormer <tituswormer@gmail.com> |
| `for-each` | 0.3.5 | MIT | Raynos |
| `format` | 0.2.2 | MIT | Sami Samhuri sami@samhuri.net |
| `function-bind` | 1.1.2 | MIT | Raynos |
| `get-intrinsic` | 1.3.0 | MIT | Jordan Harband |
| `get-proto` | 1.0.1 | MIT | Jordan Harband |
| `gopd` | 1.2.0 | MIT | Jordan Harband |
| `has-property-descriptors` | 1.0.2 | MIT | Inspect JS |
| `has-symbols` | 1.1.0 | MIT | Jordan Harband |
| `has-tostringtag` | 1.0.2 | MIT | Inspect JS |
| `hasown` | 2.0.4 | MIT | Jordan Harband and contributors |
| `highlight.js` | 10.7.3 | BSD-3-Clause | Ivan Sagalaev |
| `ieee754` | 1.2.1 | BSD-3-Clause | Fair Oaks Labs, Inc |
| `immutable` | 5.2.1 | MIT | Lee Byron and other contributors |
| `is-callable` | 1.2.7 | MIT | Jordan Harband |
| `is-typed-array` | 1.1.15 | MIT | Jordan Harband |
| `isarray` | 2.0.5 | MIT | Julian Gruber <julian@juliangruber.com> |
| `js-file-download` | 0.4.12 | MIT | Kenneth Jiang |
| `js-yaml` | 4.3.3 | MIT | Vitaly Puzrin |
| `lodash` | 4.18.1 | MIT | OpenJS Foundation and other contributors <https://openjsf.org/> |
| `lodash.debounce` | 4.0.8 | MIT | jQuery Foundation and other contributors |
| `lowlight` | 1.20.0 | MIT | Titus Wormer <tituswormer@gmail.com> |
| `math-intrinsics` | 1.1.0 | MIT | ECMAScript Shims |
| `minim` | 0.23.8 | MIT | Stephen Mizell |
| `neotraverse` | 1.0.1 | MIT | Puru Vijay |
| `openapi-path-templating` | 2.3.0 | Apache-2.0 | Vladimír Gorej |
| `openapi-server-url-templating` | 1.3.0 | Apache-2.0 | Vladimír Gorej |
| `possible-typed-array-names` | 1.1.0 | MIT | Jordan Harband |
| `prop-types` | 15.8.1 | MIT | Facebook, Inc |
| `querystringify` | 2.2.0 | MIT | Unshift.io, Arnout Kazemier,  the Contributors |
| `ramda` | 0.30.1 | MIT | Scott Sauyet and Michael Hurley |
| `ramda-adjunct` | 5.1.0 | BSD-3-Clause | Vladimír Gorej and the Ramda Adjunct contributors |
| `randexp` | 0.5.3 | MIT | fent |
| `react` | 18.3.1 | MIT | Facebook, Inc. and its affiliates |
| `react-copy-to-clipboard` | 5.1.1 | MIT | Nik Butenko |
| `react-debounce-input` | 3.3.0 | MIT | Nik Butenko |
| `react-dom` | 18.3.1 | MIT | Facebook, Inc. and its affiliates |
| `react-immutable-proptypes` | 2.2.0 | MIT | James Burnett |
| `react-immutable-pure-component` | 2.2.2 | MIT | Piotr Tomasz Monarski |
| `react-redux` | 9.3.2 | MIT | Dan Abramov |
| `react-syntax-highlighter` | 16.1.2 | MIT | Conor Hastings |
| `redux` | 5.0.1 | MIT | Dan Abramov |
| `remarkable` | 2.0.1 | MIT | Jon Schlinkert |
| `repeat-string` | 1.6.1 | MIT | Jon Schlinkert |
| `requires-port` | 1.0.0 | MIT | Unshift.io, Arnout Kazemier,  the Contributors |
| `reselect` | 5.4.0 | MIT | Reselect Contributors |
| `ret` | 0.2.2 | MIT | fent |
| `safe-buffer` | 5.2.1 | MIT | Feross Aboukhadijeh |
| `scheduler` | 0.23.2 | MIT | Facebook, Inc. and its affiliates |
| `serialize-error` | 8.1.0 | MIT | Sindre Sorhus <sindresorhus@gmail.com> (https://sindresorhus.com) |
| `set-function-length` | 1.2.2 | MIT | Jordan Harband and contributors |
| `short-unique-id` | 5.3.2 | Apache-2.0 | Short Unique ID Contributors |
| `swagger-client` | 3.39.0 | Apache-2.0 | SmartBear Software Inc |
| `to-buffer` | 1.2.2 | MIT | Mathias Buus |
| `toggle-selection` | 1.0.6 | MIT | sudodoki (author; no copyright line in the package) |
| `ts-mixer` | 6.0.4 | MIT | Tanner Nielsen |
| `typed-array-buffer` | 1.0.3 | MIT | Jordan Harband |
| `url-parse` | 1.5.10 | MIT | Unshift.io, Arnout Kazemier,  the Contributors |
| `which-typed-array` | 1.1.24 | MIT | Jordan Harband |
| `xml-but-prettier` | 1.0.1 | MIT | Jonathan Persson |
| `zenscroll` | 4.0.2 | Unlicense | None named (given to the public domain); written by Gabor Lenard |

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
the library. None of the Apache-2.0 libraries (Swagger UI, DOMPurify and the other
Apache-2.0 parts of its bundle, flexsearch, long, web-vitals and the MaxMind
reader) has a NOTICE file in this repository. The bundle's licence file is made
from each package's licence and notice files.
