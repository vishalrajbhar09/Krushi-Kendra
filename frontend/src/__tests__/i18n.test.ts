import React from 'react';
import { render, screen, fireEvent } from '@testing-library/react';
import { I18nProvider, useI18n } from '../i18n';

function Probe() {
  const { lang, setLang, t } = useI18n();
  return React.createElement(
    'div',
    null,
    React.createElement('span', { 'data-testid': 'lang' }, lang),
    React.createElement('span', { 'data-testid': 'label' }, t('nav.dashboard')),
    React.createElement('button', { onClick: () => setLang('hi') }, 'Switch HI')
  );
}

describe('i18n EN/HI persistence', () => {
  beforeEach(() => {
    localStorage.clear();
  });

  test('language toggle switches to Hindi and persists across reload', () => {
    const { unmount } = render(
      React.createElement(I18nProvider, null, React.createElement(Probe))
    );

    expect(screen.getByTestId('lang').textContent).toBe('en');
    expect(screen.getByTestId('label').textContent).toBe('Dashboard');

    fireEvent.click(screen.getByText('Switch HI'));

    expect(localStorage.getItem('lang')).toBe('hi');
    expect(screen.getByTestId('lang').textContent).toBe('hi');
    expect(screen.getByTestId('label').textContent).toBe('डैशबोर्ड');

    unmount();

    render(
      React.createElement(I18nProvider, null, React.createElement(Probe))
    );
    expect(screen.getByTestId('lang').textContent).toBe('hi');
    expect(screen.getByTestId('label').textContent).toBe('डैशबोर्ड');
  });
});
