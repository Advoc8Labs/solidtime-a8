// Post-processes the client that openapi-zod-client generates (npm run zod:generate).
//
// The generated client declares every endpoint in one makeApi([...]) call. The
// inferred type of that array, and of the Zodios client built from it, is now
// longer than TypeScript will write into a declaration file, so any build that
// emits declarations (tsc with "declaration", vue-tsc --emitDeclarationOnly,
// vite-plugin-dts) fails with TS7056.
//
// This script splits the endpoints into several smaller makeApi([...]) calls,
// joins them back with an explicitly typed tuple, and annotates the exported
// client with ZodiosInstance. The endpoints and their order are unchanged.
// Running it again on an already processed file changes nothing.
//
// Usage: node resources/js/packages/api/scripts/split-endpoints.mjs <client.ts> [chunk size]

import { readFileSync, writeFileSync } from 'node:fs';

const [file, chunkSizeArg = '20'] = process.argv.slice(2);
if (!file) {
    console.error('Usage: split-endpoints.mjs <client.ts> [chunk size]');
    process.exit(1);
}
const chunkSize = Number(chunkSizeArg);

const lines = readFileSync(file, 'utf8').split('\n');

const start = lines.indexOf('const endpoints = makeApi([');
if (start === -1) {
    console.log(`${file}: endpoints already split, nothing to do`);
    process.exit(0);
}
const end = lines.indexOf(']);', start);
if (end === -1) {
    throw new Error(`${file}: could not find the end of the endpoints array`);
}

// Each endpoint is an object literal that opens with "    {" and closes with "    },".
const entries = [];
let current = null;
for (const line of lines.slice(start + 1, end)) {
    if (line === '    {') {
        current = [];
    }
    if (current === null) {
        throw new Error(`${file}: unexpected line outside an endpoint: ${line}`);
    }
    current.push(line);
    if (line === '    },') {
        entries.push(current);
        current = null;
    }
}
if (current !== null || entries.length === 0) {
    throw new Error(`${file}: could not parse the endpoints array`);
}

const names = [];
const output = [];
for (let i = 0; i < entries.length; i += chunkSize) {
    const name = `endpoints${names.length}`;
    names.push(name);
    output.push(`const ${name} = makeApi([`, ...entries.slice(i, i + chunkSize).flat(), ']);', '');
}
output.push(
    'const endpoints: [',
    ...names.map((name) => `    ...typeof ${name},`),
    '] = [',
    ...names.map((name) => `    ...${name},`),
    '];'
);
lines.splice(start, end - start + 1, ...output);

let source = lines.join('\n');

const replacements = [
    [
        "import { makeApi, Zodios, type ZodiosOptions } from '@zodios/core';",
        "import { makeApi, Zodios, type ZodiosInstance, type ZodiosOptions } from '@zodios/core';",
    ],
    [
        "export const api = new Zodios('/api', endpoints);",
        "export const api: ZodiosInstance<typeof endpoints> = new Zodios('/api', endpoints);",
    ],
    [
        'export function createApiClient(baseUrl: string, options?: ZodiosOptions) {',
        'export function createApiClient(\n    baseUrl: string,\n    options?: ZodiosOptions\n): ZodiosInstance<typeof endpoints> {',
    ],
];
for (const [from, to] of replacements) {
    if (!source.includes(from)) {
        throw new Error(`${file}: expected to find: ${from}`);
    }
    source = source.replace(from, to);
}

writeFileSync(file, source);
console.log(`${file}: split ${entries.length} endpoints into ${names.length} chunks`);
