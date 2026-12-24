import React, { createContext, useContext, useState } from 'react';
import { en, type TranslationKey } from './en';
import { hi } from './hi';

export type { TranslationKey };
export type Lang = 'en' | 'hi';

interface I18nContextValue {
  lang: Lang;
  setLang: (next: Lang) => void;
  t: (key: TranslationKey) => string;
}

const I18nContext = createContext<I18nContextValue>({
  lang: 'en',
  setLang: () => {},
  t: (key) => en[key],
});

export function I18nProvider({ children }: { children: React.ReactNode }) {
  const [lang, setLangState] = useState<Lang>(() => {
    const saved = localStorage.getItem('lang');
    return saved === 'hi' ? 'hi' : 'en';
  });

  const setLang = (next: Lang) => {
    localStorage.setItem('lang', next);
    setLangState(next);
  };

  const t = (key: TranslationKey): string => {
    return lang === 'hi' ? hi[key] : en[key];
  };

  return React.createElement(
    I18nContext.Provider,
    { value: { lang, setLang, t } },
    children
  );
}

export function useI18n(): I18nContextValue {
  return useContext(I18nContext);
}
