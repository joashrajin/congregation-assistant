import { defineConfig, globalIgnores } from "eslint/config";
import tseslint from "typescript-eslint";

// Lints the WordPress plugin's JavaScript and its JS/TS tests (see the "lint"
// script in package.json). These are the rules the plugin files already got
// from the Next.js TypeScript preset before the Raspberry Pi app was retired:
// typescript-eslint's recommended set, with two rules lowered to warnings.
export default defineConfig([
  globalIgnores([
    "android-app/**/build/**",
    "wordpress-plugin/**/vendor/**",
    "wordpress-plugin/dist/**",
  ]),
  ...tseslint.configs.recommended,
  {
    rules: {
      "no-var": "error",
      "prefer-const": "error",
      "@typescript-eslint/no-unused-vars": "warn",
      "@typescript-eslint/no-unused-expressions": "warn",
    },
  },
]);
