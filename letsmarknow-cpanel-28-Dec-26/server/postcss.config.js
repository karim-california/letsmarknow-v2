// Tailwind v4 runs through @tailwindcss/vite (see vite.config.js).
// This empty config stops Vite/PostCSS from walking up to the repo-root
// postcss.config.js, which is Tailwind v3 for the extension and breaks
// the server build with "@layer base is used but no matching
// @tailwind base directive is present".
export default {
    plugins: {},
};
