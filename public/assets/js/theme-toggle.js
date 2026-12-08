// Wires every theme control on the page (selects and radio groups) to the
// theme applied by theme.js, and keeps them in agreement with each other.
window.addEventListener('DOMContentLoaded', () => {
  const theme = window.chitchatTheme;
  if (!theme) return;

  const selects = [...document.querySelectorAll('select[data-theme-select]')];
  const radios = [...document.querySelectorAll('input[type="radio"][data-theme-radio]')];
  const schemeRadios = [...document.querySelectorAll('input[type="radio"][data-scheme-radio]')];
  // #462 PR 5: a light- or dark-only installation theme. While it is the member's look the mode
  // is the theme's, so the mode select gives way to a note; with a built-in scheme it returns.
  const selectFields = [...document.querySelectorAll('[data-theme-select-field]')];
  const onlyModeNotes = [...document.querySelectorAll('[data-theme-only-mode]')];
  const showModeChoice = () => {
    if (onlyModeNotes.length === 0) return;
    const forced = theme.forcedMode() !== null;
    for (const field of selectFields) field.classList.toggle('theme-mode-away', forced);
    for (const note of onlyModeNotes) note.classList.toggle('theme-mode-away', !forced);
  };

  const show = (value) => {
    for (const select of selects) select.value = value;
    for (const radio of radios) radio.checked = radio.value === value;
  };

  for (const select of selects) {
    select.addEventListener('change', () => {
      theme.set(select.value);
      show(select.value);
    });
  }
  for (const radio of radios) {
    radio.addEventListener('change', () => {
      if (!radio.checked) return;
      theme.set(radio.value);
      show(radio.value);
    });
  }
  const showScheme = (value) => {
    for (const radio of schemeRadios) radio.checked = radio.value === value;
  };
  for (const radio of schemeRadios) {
    radio.addEventListener('change', () => {
      if (!radio.checked) return;
      theme.setScheme(radio.value);
      showScheme(radio.value);
      showModeChoice();
    });
  }

  show(theme.preference());
  showScheme(theme.scheme());
  showModeChoice();
  // A choice made in another tab.
  window.addEventListener('chitchat:appearance-changed', () => {
    show(theme.preference());
    showScheme(theme.scheme());
    showModeChoice();
  });
});
