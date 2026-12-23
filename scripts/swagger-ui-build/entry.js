// Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
// All rights reserved.
//
// This source code is proprietary and confidential.
// Unauthorised copying, modification, or distribution is strictly prohibited.

// The only file build.mjs starts from. It takes Swagger UI's own package and
// puts it under the name our page's init.js expects, which is the same name the
// official ready-made file uses (D-162).
// Reference: https://swagger.io/docs/open-source-tools/swagger-ui/usage/installation/

import SwaggerUI from "swagger-ui"; // Swagger UI and everything it needs.

window.SwaggerUIBundle = SwaggerUI; // init.js calls SwaggerUIBundle(...) and SwaggerUIBundle.presets.apis.
