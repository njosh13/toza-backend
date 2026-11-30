import { createRequire } from "node:module";
import { writeFileSync } from "node:fs";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";

const [dir, out] = process.argv.slice(2);

if (!dir || !out) {
    console.error("usage: export-schemas.mjs <schemas dir> <output.json>");
    process.exit(1);
}

// Resolve packages from the directory the command is run in, not from this file.
const fromCwd = createRequire(resolve(process.cwd(), "package.json"));
const load = async (name) => import(pathToFileURL(fromCwd.resolve(name)).href);

let v3Converter;
let zod;
try {
    zod = (await load("zod")).z;
} catch {
    console.error("Cannot find zod. Run this from the frontend repo.");
    process.exit(1);
}

const convert = async (schema) => {
    if (schema._zod && typeof zod.toJSONSchema === "function") {
        // Zod 4
        return zod.toJSONSchema(schema, {
            unrepresentable: "any",
            io: "output",
        });
    }

    if (!v3Converter) {
        try {
            const mod = await load("zod-to-json-schema");
            v3Converter =
                mod.zodToJsonSchema ??
                mod.default?.zodToJsonSchema ??
                mod.default;
        } catch {
            console.error(
                "Cannot find zod-to-json-schema. Run this from the frontend repo after: npm i -D zod-to-json-schema tsx",
            );
            process.exit(1);
        }
    }

    return v3Converter(schema, {
        target: "jsonSchema7",
        $refStrategy: "none",
        effectStrategy: "any",
    });
};

const schemas = await import(pathToFileURL(resolve(dir, "index.ts")).href);
const result = {};

for (const [name, schema] of Object.entries(schemas)) {
    if (!name.endsWith("Response") || typeof schema?.safeParse !== "function")
        continue;

    result[name] = await convert(schema);
}

writeFileSync(out, JSON.stringify(result, null, 2) + "\n");
console.log(`${Object.keys(result).length} schemas -> ${out}`);
