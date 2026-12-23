<?xml version="1.0" encoding="UTF-8"?>
<!--
  Copyright (c) 2024-2026 MWBM Partners Ltd (MWservices). All rights reserved.

  XSLT 1.0 stylesheet that renders the create-API <response> XML document into
  a small, self-contained, human-friendly HTML page. Browsers that receive the
  XML (via the xml-stylesheet processing instruction) apply this transform;
  programmatic clients consume the raw XML directly.
-->
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">

    <xsl:output method="html" encoding="UTF-8" indent="yes"/>

    <xsl:template match="/response">
        <html lang="en-GB">
            <head>
                <title>Go2My.Link — Create Short URL</title>
                <meta name="viewport" content="width=device-width, initial-scale=1"/>
                <style type="text/css">
                    /* The visitor's device decides: light or dark, more contrast, movement
                       and Windows high-contrast themes. Nothing is stored (#354, D-079). */
                    /* Light. */
                    :root {
                        color-scheme: light dark; /* The browser's own parts follow too. */
                        --g2ml-xsl-page: #f6f8fa; /* Behind the card. */
                        --g2ml-xsl-card: #ffffff; /* The card. */
                        --g2ml-xsl-line: #6e7781; /* The card's edge. */
                        --g2ml-xsl-text: #1f2328; /* Words. */
                        --g2ml-xsl-muted: #59636e; /* Labels. */
                        --g2ml-xsl-success: #116329; /* The success heading. */
                        --g2ml-xsl-error: #a40e26; /* The failure heading. */
                        --g2ml-xsl-link: #0550ae; /* The link and the focus ring. */
                    }
                    @media (prefers-color-scheme: dark) {
                        :root {
                            --g2ml-xsl-page: #0d1117; /* Behind the card. */
                            --g2ml-xsl-card: #161b22; /* The card. */
                            --g2ml-xsl-line: #6e7681; /* The card's edge. */
                            --g2ml-xsl-text: #e6edf3; /* Words. */
                            --g2ml-xsl-muted: #8b949e; /* Labels. */
                            --g2ml-xsl-success: #3fb950; /* The success heading. */
                            --g2ml-xsl-error: #ff7b72; /* The failure heading. */
                            --g2ml-xsl-link: #58a6ff; /* The link and the focus ring. */
                        }
                    }
                    @media (prefers-contrast: more) {
                        :root {
                            --g2ml-xsl-page: #ffffff; /* Behind the card. */
                            --g2ml-xsl-card: #ffffff; /* The card. */
                            --g2ml-xsl-line: #000000; /* The card's edge. */
                            --g2ml-xsl-text: #000000; /* Words. */
                            --g2ml-xsl-muted: #000000; /* Labels. */
                            --g2ml-xsl-success: #0f4d29; /* The success heading. */
                            --g2ml-xsl-error: #8a0010; /* The failure heading. */
                            --g2ml-xsl-link: #0a3d7a; /* The link and the focus ring. */
                        }
                    }
                    @media (prefers-contrast: more) and (prefers-color-scheme: dark) {
                        :root {
                            --g2ml-xsl-page: #000000; /* Behind the card. */
                            --g2ml-xsl-card: #000000; /* The card. */
                            --g2ml-xsl-line: #ffffff; /* The card's edge. */
                            --g2ml-xsl-text: #ffffff; /* Words. */
                            --g2ml-xsl-muted: #ffffff; /* Labels. */
                            --g2ml-xsl-success: #8ee6b4; /* The success heading. */
                            --g2ml-xsl-error: #ffb3ba; /* The failure heading. */
                            --g2ml-xsl-link: #9ecbff; /* The link and the focus ring. */
                        }
                    }
                    body {
                        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; /* The system's letters. */
                        margin: 0; /* No gap. */
                        padding: 2rem; /* Space around. */
                        background-color: var(--g2ml-xsl-page); /* The page. */
                        color: var(--g2ml-xsl-text); /* Words. */
                    }
                    .card {
                        max-width: 40rem; /* Not too wide. */
                        margin: 0 auto; /* Centred. */
                        background-color: var(--g2ml-xsl-card); /* The card. */
                        border: 1px solid var(--g2ml-xsl-line); /* Its edge. */
                        border-radius: 0.75rem; /* Round corners. */
                        padding: 1.5rem 2rem; /* Space inside. */
                    }
                    h1 {
                        font-size: 1.25rem; /* Heading size. */
                        margin-top: 0; /* No gap above. */
                    }
                    .status-success {
                        color: var(--g2ml-xsl-success); /* Success. */
                    }
                    .status-error {
                        color: var(--g2ml-xsl-error); /* Failure. */
                    }
                    .short-url {
                        font-size: 1.1rem; /* Slightly large. */
                        word-break: break-all; /* A long address wraps. */
                    }
                    .short-url a {
                        color: var(--g2ml-xsl-link); /* The link. */
                    }
                    a:focus-visible {
                        outline: 3px solid var(--g2ml-xsl-link); /* A ring that can be seen. */
                        outline-offset: 2px; /* Clear of the words. */
                    }
                    dl {
                        margin: 1rem 0 0 0; /* Space above. */
                    }
                    dt {
                        font-weight: bold; /* Labels stand out. */
                        color: var(--g2ml-xsl-muted); /* Quieter. */
                        margin-top: 0.75rem; /* Space above. */
                    }
                    dd {
                        margin: 0.25rem 0 0 0; /* Close to its label. */
                        word-break: break-all; /* Long values wrap. */
                    }
                    @media (prefers-contrast: more) {
                        a:focus-visible {
                            outline-width: 5px; /* A thicker ring. */
                        }
                    }
                    @media (prefers-reduced-motion: reduce) {
                        * {
                            animation: none !important; /* Nothing moves. */
                            transition: none !important; /* Changes happen at once. */
                            scroll-behavior: auto !important; /* No gliding. */
                        }
                    }
                    @media (forced-colors: active) {
                        a:focus-visible {
                            outline-color: Highlight; /* In the theme's highlight colour. */
                        }
                    }
                </style>
            </head>
            <body>
                <div class="card">
                    <xsl:choose>
                        <xsl:when test="success = 'true'">
                            <h1 class="status-success">Short URL created</h1>
                            <p class="short-url">
                                <a href="{shortURL}">
                                    <xsl:value-of select="shortURL"/>
                                </a>
                            </p>
                            <dl>
                                <xsl:if test="shortCode != ''">
                                    <dt>Short code</dt>
                                    <dd>
                                        <xsl:value-of select="shortCode"/>
                                    </dd>
                                </xsl:if>
                            </dl>
                        </xsl:when>
                        <xsl:otherwise>
                            <h1 class="status-error">Request failed</h1>
                            <p>
                                <xsl:choose>
                                    <xsl:when test="error != ''">
                                        <xsl:value-of select="error"/>
                                    </xsl:when>
                                    <xsl:otherwise>
                                        <xsl:text>An unknown error occurred.</xsl:text>
                                    </xsl:otherwise>
                                </xsl:choose>
                            </p>
                        </xsl:otherwise>
                    </xsl:choose>
                </div>
            </body>
        </html>
    </xsl:template>

</xsl:stylesheet>
