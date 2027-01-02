import React, { createContext, useContext, useState, useEffect } from 'react';

const ThemeSwitcher = createContext();

export const ThemeSwitcherProvider = ({ children }) => {
    // define state darkMode
    // Bawaan tema gelap (biru tua seperti halaman login); pilihan pengguna tetap diingat.
    const [darkMode, setDarkMode] = useState(
        localStorage.getItem('darkMode') !== 'false'
    )

    useEffect(() => {
        const root = document.documentElement;
        const toggleTransition = () => {
            root.classList.add('no-transition');
            setTimeout(() => {
                root.classList.remove('no-transition');
            }, 0);
        };

        toggleTransition();

        if (darkMode)
            document.body.classList.add('dark');
        else
            document.body.classList.remove('dark');

        // set darkMode in localstorage
        localStorage.setItem('darkMode', darkMode);
    }, [darkMode]);

    // Di kertas selalu tampilan terang; setelah mencetak kembali ke pilihan pengguna.
    useEffect(() => {
        const before = () => document.body.classList.remove('dark');
        const after = () => document.body.classList.toggle('dark', darkMode);
        window.addEventListener('beforeprint', before);
        window.addEventListener('afterprint', after);
        return () => {
            window.removeEventListener('beforeprint', before);
            window.removeEventListener('afterprint', after);
        };
    }, [darkMode]);

    const themeSwitcher = () => setDarkMode(!darkMode);

    return (
        <ThemeSwitcher.Provider value={{ darkMode, themeSwitcher }}>
            {children}
        </ThemeSwitcher.Provider>
    )
}

export const useTheme = () => useContext(ThemeSwitcher);
