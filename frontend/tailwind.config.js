/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{ts,tsx}'],
  theme: {
    extend: {
      colors: {
        // Brand Palette (CSS Variables mapped to Tailwind)
        brand: {
          primary: '#1689D8',      // Primary Brand Blue - core CTA buttons
          highlight: '#52B6F2',    // Bright Cyan/Sky Highlight - active badges, mascot
          deep: '#0B4F8A',         // Deep Navy/Shadow Blue - gradient depth, hover/pressed
        },
        ink: {
          dark: '#14171A',         // Ink/Outline Charcoal - headings, outlines
        },
        surface: {
          light: '#FFFFFF',        // Clean Canvas White - backgrounds, cards
        },
        silver: {
          muted: '#C8D0D8',        // Metallic Silver/Slate - borders, dividers
        },
        accent: {
          coral: '#E04856',        // Accent Coral - destructive actions, alerts
        },
        // Semantic aliases for easy use
        primary: '#1689D8',
        'primary-hover': '#0B4F8A',
        'primary-light': '#52B6F2',
        background: '#FFFFFF',
        'background-alt': '#F8FAFC',
        text: '#14171A',
        'text-muted': '#64748B',
        border: '#C8D0D8',
        'border-focus': '#1689D8',
        destructive: '#E04856',
        'destructive-hover': '#C0392B',
      },
      fontFamily: {
        sans: ['Inter', 'Noto Sans Bengali', 'sans-serif'],
        bengali: ['Noto Sans Bengali', 'sans-serif'],
      },
      boxShadow: {
        'brand': '0 4px 14px 0 rgba(22, 137, 216, 0.25)',
        'brand-hover': '0 6px 20px 0 rgba(11, 79, 138, 0.3)',
        'card': '0 1px 3px 0 rgba(20, 23, 26, 0.08), 0 1px 2px -1px rgba(20, 23, 26, 0.08)',
        'card-hover': '0 4px 6px -1px rgba(20, 23, 26, 0.1), 0 2px 4px -2px rgba(20, 23, 26, 0.1)',
      },
    },
  },
  plugins: [],
}