import { defineConfig } from 'vite';
import { fileURLToPath } from 'node:url';

// The real admin front end (entry/cms.js, which loads entry/forms.js and the form component), built unchanged. The sources live outside this
// directory, so the bare imports are pointed at the node_modules installed here.
const nm = fileURLToPath(new URL('./node_modules/', import.meta.url));
const pkgs = ['bootstrap', '@hotwired/turbo', '@hotwired/stimulus', '@fortawesome/fontawesome-free', '@tiptap/core', '@tiptap/pm', '@tiptap/starter-kit', '@tiptap/extension-image', '@tiptap/extension-table'];

export default defineConfig({
    base: '/dist/',
    root: fileURLToPath(new URL('.', import.meta.url)),
    resolve: { alias: Object.fromEntries(pkgs.map((p) => [p, nm + p])) },
    css: { preprocessorOptions: { scss: { quietDeps: true, loadPaths: [nm], silenceDeprecations: ['import', 'global-builtin', 'color-functions'] } } },
    build: {
        outDir: 'dist',
        emptyOutDir: true,
        rollupOptions: {
            input: { cms: fileURLToPath(new URL('../../src/Resources/assets/entry/cms.js', import.meta.url)) },
            output: { entryFileNames: '[name].js', chunkFileNames: 'chunks/[name]-[hash].js', assetFileNames: 'assets/[name]-[hash][extname]' },
        },
    },
});
