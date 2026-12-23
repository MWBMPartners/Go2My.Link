// Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
// All rights reserved.
//
// This source code is proprietary and confidential.
// Unauthorised copying, modification, or distribution is strictly prohibited.

// Stands in for the "minimatch" package, whose licence (BlueOak-1.0.0) is not on
// our approved list (D-162). One Swagger UI part imports it to compare a web
// address with a list of allowed patterns. Nothing on our page sets such a list,
// so it is never called, and the official ready-made file does not carry it.
// It answers "no match", so if a list were ever set, nothing extra is fetched.

/**
 * Says that no pattern matches.
 *
 * @returns {boolean} Always false.
 */
export function minimatch()
{
    return false; // Never allow by pattern.
}
