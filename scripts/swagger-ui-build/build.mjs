// Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
// All rights reserved.
//
// This source code is proprietary and confidential.
// Unauthorised copying, modification, or distribution is strictly prohibited.

// Makes three files in web/Go2My.Link/public_html/api/docs/swagger/vendor/ (D-162):
//   swagger-ui-bundle.js               Swagger UI and everything inside it, one file
//   swagger-ui-bundle.js.LICENSES.txt  the licence of every package inside that file
//   swagger-ui.css                     Swagger UI's own stylesheet, copied unchanged
// Run it through build.sh, which first installs the locked packages. The same
// lock file gives the same bytes every time.
// Reference: https://esbuild.github.io/api/

import * as esbuild from "esbuild"; // The bundler.
import fs from "node:fs"; // Reading and writing files.
import path from "node:path"; // Building file paths.
import { fileURLToPath } from "node:url"; // This file's own place on disk.

const here = path.dirname(fileURLToPath(import.meta.url)); // This folder.
const vendor = path.join(here, "../../web/Go2My.Link/public_html/api/docs/swagger/vendor"); // Where the files go.

const result = await esbuild.build({ // Make the one file.
    absWorkingDir: here, // So no path of this computer ends up in the output.
    entryPoints: ["entry.js"], // Where to start.
    bundle: true, // Everything in one file.
    minify: true, // As small as the official file.
    format: "iife", // A plain <script>, not a module.
    platform: "browser", // Choose each package's browser version.
    target: ["es2020"], // Browsers from 2020 on.
    define: { // Names that only exist in Node.js.
        "global": "window", // Node's name for the top-level object.
        "process.env.NODE_ENV": "\"production\"" // React's smaller, quiet version.
    },
    alias: { // Keeps two packages out whose licences are not on our approved list (D-162).
        "autolinker": "./node_modules/autolinker/dist/autolinker.js", // Its own ready-made file, same version, needs no tslib.
        "minimatch": "./minimatch-stub.js" // Never called on our page; see the file.
    },
    legalComments: "none", // The licences go in their own file, below.
    banner: { js: "/*! Swagger UI built by scripts/swagger-ui-build (D-162). Licences: swagger-ui-bundle.js.LICENSES.txt */" }, // First line.
    metafile: true, // Says which files went in.
    outfile: path.join(vendor, "swagger-ui-bundle.js") // The result.
});

const folders = new Set(); // The folder of each package inside the bundle.
const output = Object.values(result.metafile.outputs)[0]; // The one output file.

for (const [input, detail] of Object.entries(output.inputs)) // Each file that went in.
{
    const found = input.match(/^(.*node_modules\/(?:@[^/]+\/)?[^/]+)\//); // The innermost package folder.

    if (found !== null && detail.bytesInOutput > 0) // Part of a package, and some of it was kept.
    {
        folders.add(found[1]); // Remember the package.
    }
}

const packages = new Map(); // "name version" to its text.

for (const folder of folders) // Each package.
{
    const manifest = JSON.parse(fs.readFileSync(path.join(here, folder, "package.json"), "utf8")); // Its own description.
    const names = fs.readdirSync(path.join(here, folder)).filter((name) => { return /^(licen[sc]e|copying|notice)/i.test(name) && fs.statSync(path.join(here, folder, name)).isFile(); }).sort(); // Its licence files.
    let licence = manifest.license; // The licence it declares.

    if (licence === undefined && Array.isArray(manifest.licenses)) // The older way of writing it.
    {
        licence = manifest.licenses.map((entry) => { return entry.type; }).join(" OR "); // Its names.
    }

    if (typeof licence !== "string") // Some packages say nothing here.
    {
        licence = "see the text below"; // The file says it.
    }

    let text = "=".repeat(78) + "\n" + manifest.name + " " + manifest.version + "\nLicence: " + licence + "\n" + "=".repeat(78) + "\n"; // The heading.

    for (const name of names) // Each licence file.
    {
        text = text + "\n" + fs.readFileSync(path.join(here, folder, name), "utf8").replace(/\r\n/g, "\n").trim() + "\n"; // Its words.
    }

    if (names.length === 0) // The package ships no licence file.
    {
        text = text + "\nThe published package has no licence file.\n"; // Say so.
        const readme = fs.readdirSync(path.join(here, folder)).find((name) => { return /^readme/i.test(name); }); // Its read-me.

        if (readme !== undefined) // There is one.
        {
            const words = fs.readFileSync(path.join(here, folder, readme), "utf8").replace(/\r\n/g, "\n"); // Its words.
            const start = words.search(/^#*[ \t]*licen[sc]e[ \t]*$/im); // Its licence heading.

            if (start !== -1) // It has one.
            {
                text = text + "Its read-me says:\n\n" + words.slice(start).trim() + "\n"; // Keep that part.
            }
        }

        if (manifest.author !== undefined) // It does name an author.
        {
            let author = manifest.author; // A string, or an object with a name.

            if (typeof author !== "string") // An object.
            {
                author = author.name; // Take the name.
            }

            text = text + "Author named in its package.json: " + author + "\n"; // Credit them.
        }
    }

    packages.set(manifest.name + " " + manifest.version, text); // Once per name and version.
}

const heading = "Licences of the packages inside swagger-ui-bundle.js (" + packages.size + " packages).\nMade by scripts/swagger-ui-build/build.mjs. Do not edit by hand.\n\n"; // The top of the file.
const body = [...packages.keys()].sort().map((key) => { return packages.get(key); }).join("\n"); // In name order.

fs.writeFileSync(path.join(vendor, "swagger-ui-bundle.js.LICENSES.txt"), heading + body); // Write the licences.
fs.copyFileSync(path.join(here, "node_modules/swagger-ui/dist/swagger-ui.css"), path.join(vendor, "swagger-ui.css")); // The stylesheet.

console.log("Built with " + packages.size + " packages inside."); // Report.
