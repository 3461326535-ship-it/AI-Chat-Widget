import path from "path";
import react from "@vitejs/plugin-react";
import { defineConfig } from "vite";

/**
 * Build the WordPress widget bundle from the React sources in this directory.
 *
 * Output: ../../assets/js/lisun-chat.js  (loaded by includes/class-embed.php
 * as a classic script, so the build must stay an IIFE with no top-level
 * import/export).
 *
 * Run:  cd frontend && npm ci && npm run build:widget
 */
export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      "@": path.resolve(__dirname, "./src"),
    },
  },
  build: {
    lib: {
      entry: path.resolve(__dirname, "src/widget-main.tsx"),
      name: "LisunChat",
      formats: ["iife"],
      fileName: () => "lisun-chat.js",
    },
    rollupOptions: {
      output: {
        globals: {},
        // WordPress enqueues the file as a classic script; exporting the UMD
        // wrapper would add module syntax that a plain <script> cannot run.
        extend: false,
      },
    },
    outDir: path.resolve(__dirname, "../assets/js"),
    emptyOutDir: false,
    cssCodeSplit: false,
  },
  define: {
    "process.env.NODE_ENV": JSON.stringify("production"),
  },
});
