/** @type {import('tailwindcss').Config} */
const defaultTheme = require('tailwindcss/defaultTheme');

module.exports = {
    content: [
        './templates/**/*.twig',
        './assets/js/**/*.js',
    ],
    // varianti dei componenti composte nelle macro Twig (es. 'ui-badge-' ~ tone)
    safelist: [{ pattern: /^ui-(btn|badge)-(sm|primary|accent|ok|secondary|danger|ghost|warn|info|neutral|dark)$/ }],
    theme: {
        extend: {
            fontFamily: {
                // font self-hosted (scripts/copy-js.mjs → public/assets/fonts)
                sans: ['"Inter Variable"', ...defaultTheme.fontFamily.sans],
                // titoli delle pagine pubbliche: Archivo largo (asse wdth)
                display: ['"Archivo Variable"', '"Inter Variable"', ...defaultTheme.fontFamily.sans],
            },
            colors: {
                // ── Direzione C «Vetrina + Banco» (docs: audit grafico) ──
                // Le scale Tailwind già usate nei template sono rimappate sui
                // token, così il cambio di palette non tocca il markup.
                // neutri caldi: 100 = carta, 300 = filetti, 500 = testo
                // secondario, 700 = inchiostro 2, 900 = inchiostro
                neutral: {
                    50: '#FAF9F5',
                    100: '#F4F2EC',
                    200: '#E8E5DC',
                    300: '#DDD9CF',
                    400: '#A5A198',
                    500: '#6F6C66',
                    600: '#58554F',
                    700: '#45433E',
                    800: '#2A2926',
                    900: '#141414',
                    950: '#0B0B0B',
                },
                // accento ambra: 400 è il colore di marca
                amber: {
                    50: '#FFF9E6',
                    100: '#FFF0BF',
                    200: '#FFE08A',
                    300: '#FFCC3D',
                    400: '#F5B400',
                    500: '#DDA100',
                    600: '#B98200',
                    700: '#B45309',
                    800: '#8A3F07',
                    900: '#6B3108',
                },
                // stati: ok, attenzione (amber-700), errore, informazione
                emerald: {
                    50: '#EEF7F1',
                    100: '#D5ECDD',
                    200: '#AFD9BE',
                    300: '#7FC09A',
                    400: '#4FA276',
                    500: '#2E8A5A',
                    600: '#1F7A4A',
                    700: '#1A653E',
                    800: '#164F32',
                    900: '#113D27',
                },
                red: {
                    50: '#FDF1F0',
                    100: '#FBDEDB',
                    200: '#F6BDB8',
                    300: '#EE928A',
                    400: '#E2635A',
                    500: '#CF3A2F',
                    600: '#B42318',
                    700: '#981D14',
                    800: '#7A1811',
                    900: '#5E130D',
                },
                sky: {
                    50: '#EFF5FB',
                    100: '#D9E7F4',
                    200: '#B5CFE8',
                    300: '#87B0D7',
                    400: '#558CC0',
                    500: '#3473AC',
                    600: '#1D5F99',
                    700: '#1A5285',
                    800: '#16446D',
                    900: '#123756',
                },
                // nomi semantici per i componenti nuovi
                ink: {
                    DEFAULT: '#141414',
                    2: '#45433E',
                    900: '#111113',
                    800: '#18181b',
                    700: '#232327',
                },
                paper: '#F4F2EC',
                line: '#DDD9CF',
                muted: '#6F6C66',
                accent: '#F5B400',
                ok: '#1F7A4A',
                warn: '#B45309',
                danger: '#B42318',
                info: '#1D5F99',
            },
            borderRadius: {
                // due raggi: 6 per controlli, 10 per riquadri
                lg: '6px',
                xl: '10px',
            },
        },
    },
    plugins: [
        require('@tailwindcss/forms'),
    ],
};
