import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
    ],

    theme: {
        extend: {
            // Ultra-wide windows: more columns instead of wider ones (DESIGN.md §5)
            screens: { '3xl': '1920px' },
            colors: {
                // Favourite / highlight badge (album-card, artist-card, room-tile, mini-player-head)
                fav: { DEFAULT: '#fbbf24', soft: '#fcd34d', ink: '#1f2937' },
            },
            fontFamily: {
                sans: ['-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'system-ui', 'sans-serif'],
            },
        },
    },

    plugins: [forms],
};
