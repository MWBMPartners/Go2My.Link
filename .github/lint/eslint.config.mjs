// Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
// All rights reserved.
//
// This source code is proprietary and confidential.
// Unauthorised copying, modification, or distribution is strictly prohibited.

// ESLint settings for the project's own browser scripts (#341), used by
// .github/workflows/standards.yml. It imports nothing, so no packages need to be
// committed. The rules catch plain mistakes and the house rules a machine can
// see (full braces, no ternary). https://eslint.org/docs/latest/rules/
export default [
    {
        files: ["**/*.js"],
        languageOptions: {
            ecmaVersion: "latest",
            sourceType: "script"
        },
        rules: {
            "constructor-super": "error",
            "curly": "error",
            "eqeqeq": "error",
            "no-const-assign": "error",
            "no-dupe-args": "error",
            "no-dupe-keys": "error",
            "no-duplicate-case": "error",
            "no-eval": "error",
            "no-implied-eval": "error",
            "no-redeclare": "error",
            "no-ternary": "error",
            "no-unreachable": "error",
            "use-isnan": "error",
            "valid-typeof": "error"
        }
    }
];
