<?php

declare(strict_types=1);

return [
    'dependencies' => ['backend'],
    'tags' => ['backend.module'],
    'imports' => [
        '@autodudes/cheddi/' => 'EXT:cheddi/Resources/Public/JavaScript/',
        // Locally vendored to keep the chat self-contained. Versions verified
        // against published CVE advisories before vendoring:
        //   marked 18.0.3 (patches CVE-2026-41680)
        //   DOMPurify 3.5.1 (patches the SAFE_FOR_TEMPLATES template re-assembly advisory fixed in 3.5.0)
        // When bumping, re-run the audit and update this comment.
        'marked' => 'EXT:cheddi/Resources/Public/JavaScript/vendor/marked.esm.js',
        'dompurify' => 'EXT:cheddi/Resources/Public/JavaScript/vendor/dompurify.es.mjs',
    ],
];
