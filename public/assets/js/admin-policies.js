// Operational settings → "Rules and legal documents" (#160, #429). The server
// assigns versions: the administrator only says whether a change is one
// members must agree to again (rules) or be told about (privacy). Publishing
// a document for the first time, or again after it was removed, always counts
// as such. The terms and the legal notice have no versions and no notices.
//
// A hosted text has a language and, optionally, a translation in the other
// language; each text has its own size limit and preview.
import { ApiError } from './api.js';
import { formatDateTime } from './datetime.js';
import {
  MARKDOWN_MAX_BYTES,
  fetchAdminPolicies,
  markdownBytes,
  previewMarkdown,
  saveAdminPolicy,
} from './policies.js';

const KINDS = ['rules', 'terms', 'privacy', 'legal_notice'];

/** The translation is in the other language; its label names that language, in English. */
const OTHER_LANGUAGE = { en: 'de', de: 'en' };
const TRANSLATION_NAMES = { de: 'German translation', en: 'English translation' };

const TITLES = {
  rules: 'Community rules',
  terms: 'Terms of service',
  privacy: 'Privacy policy',
  legal_notice: 'Legal notice',
};

const saved = {};

window.addEventListener('DOMContentLoaded', () => {
  const card = document.querySelector('.policies-card');
  if (!card) return;
  for (const form of card.querySelectorAll('form[data-policy]')) wireForm(form);
  load(card).catch(() => {});
});

async function load(card) {
  let policies;
  try {
    policies = await fetchAdminPolicies();
  } catch (error) {
    if (error instanceof ApiError && (error.status === 404 || error.status === 403)) {
      for (const form of card.querySelectorAll('form')) form.classList.add('hidden');
      document.getElementById('policies-unavailable').classList.remove('hidden');
    }
    return;
  }
  for (const kind of KINDS) {
    const form = card.querySelector(`form[data-policy="${kind}"]`);
    if (!form) continue;
    saved[kind] = policies[kind];
    fill(form, policies[kind]);
  }
}

function textParts(block) {
  return {
    markdown: block.querySelector('.policy-markdown'),
    size: block.querySelector('.policy-size'),
    preview: block.querySelector('.policy-preview'),
    previewButton: block.querySelector('[data-policy-preview]'),
  };
}

function parts(form) {
  return {
    kind: form.dataset.policy,
    versioned: !form.hasAttribute('data-unversioned'),
    source: () => form.querySelector('input[type="radio"][name$="-source"]:checked')?.value ?? 'none',
    lang: form.querySelector('.policy-lang'),
    main: textParts(form.querySelector('.policy-text[data-text="main"]')),
    translation: textParts(form.querySelector('.policy-text[data-text="translation"]')),
    translationName: form.querySelector('.policy-translation-name'),
    url: form.querySelector('.policy-url'),
    hosted: form.querySelector('.policy-hosted'),
    external: form.querySelector('.policy-external'),
    meta: form.querySelector('.policy-meta'),
    change: form.querySelector('.policy-change'),
    material: () => form.querySelector('input[name$="-material"]:checked')?.value === '1',
    summary: form.querySelector('.policy-summary'),
    summaryInput: form.querySelector('.policy-summary-input'),
    first: form.querySelector('.policy-first'),
    noneWarning: form.querySelector('.policy-none-warning'),
    error: form.querySelector('.error-text[role="alert"]'),
    submit: form.querySelector('button[type="submit"]'),
  };
}

function wireForm(form) {
  form.addEventListener('change', () => sync(form));
  form.addEventListener('input', () => sync(form));
  for (const block of form.querySelectorAll('.policy-text')) {
    textParts(block).previewButton.addEventListener('click', () => void togglePreview(form, block));
  }
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    void save(form);
  });
}

function translationLang(p) {
  return OTHER_LANGUAGE[p.lang.value] ?? 'de';
}

function fill(form, document) {
  const p = parts(form);
  form.querySelector(`input[name$="-source"][value="${document.source}"]`).checked = true;
  p.main.markdown.value = document.markdown;
  p.lang.value = document.lang;
  p.translation.markdown.value = document.translation?.markdown ?? '';
  p.url.value = document.url;
  const small = form.querySelector('input[name$="-material"][value="0"]');
  if (small) small.checked = true;
  if (p.summaryInput) p.summaryInput.value = '';
  for (const block of form.querySelectorAll('.policy-text')) closePreview(block);
  sync(form);
}

/** Shows what applies to the current choice, and nothing else. */
function sync(form) {
  const p = parts(form);
  const before = saved[p.kind] ?? { source: 'none', version: 0, markdown: '', url: '', lang: 'en', translation: null };
  const source = p.source();
  p.hosted.classList.toggle('hidden', source !== 'hosted');
  p.external.classList.toggle('hidden', source !== 'external');

  const otherLang = translationLang(p);
  p.translationName.textContent = TRANSLATION_NAMES[otherLang];
  p.translation.markdown.lang = otherLang;
  p.main.markdown.lang = p.lang.value;

  const publishing = source !== 'none';
  const wasPublished = before.source !== 'none';
  if (p.versioned) {
    // First publish, or publishing again after "None": always material.
    const alwaysMaterial = publishing && !wasPublished;
    const changed = publishing && wasPublished && (
      source !== before.source
      || (source === 'hosted' && (p.main.markdown.value !== before.markdown
        || p.lang.value !== before.lang
        || p.translation.markdown.value !== (before.translation?.markdown ?? '')))
      || (source === 'external' && p.url.value.trim() !== before.url)
    );
    p.change.classList.toggle('hidden', !changed);
    p.summary.classList.toggle('hidden', !changed || !p.material());
    p.first.classList.toggle('hidden', !alwaysMaterial);
  }
  p.noneWarning.classList.toggle('hidden', publishing || !wasPublished);

  renderSize(p.main);
  renderSize(p.translation);

  const path = p.meta.dataset.path;
  if (!wasPublished) {
    p.meta.textContent = 'Not published.';
  } else {
    const when = before.updatedAt ? formatDateTime(before.updatedAt, { dateStyle: 'medium', timeStyle: null }) : null;
    const where = before.source === 'hosted' ? `Shown at ${path}` : 'Links to your page';
    p.meta.textContent = p.versioned
      ? `${where} · last published ${when ?? 'earlier'} (version ${before.version})`
      : `${where} · last published ${when ?? 'earlier'}`;
  }
}

async function togglePreview(form, block) {
  const t = textParts(block);
  const p = parts(form);
  if (!t.preview.classList.contains('hidden')) {
    closePreview(block);
    return;
  }
  if (markdownBytes(t.markdown.value) > MARKDOWN_MAX_BYTES) {
    p.error.textContent = `The text is too long to preview: ${kilobytes(markdownBytes(t.markdown.value))} of at most ${kilobytes(MARKDOWN_MAX_BYTES)}.`;
    return;
  }
  t.previewButton.setAttribute('aria-expanded', 'true');
  t.previewButton.dataset.label ??= t.previewButton.textContent;
  t.previewButton.textContent = 'Hide preview';
  t.preview.classList.remove('hidden');
  t.preview.removeAttribute('lang');
  t.preview.textContent = 'Rendering preview…';
  try {
    // Rendered and sanitised by the same server renderer as the public page.
    const html = await previewMarkdown(t.markdown.value);
    if (html) {
      // The preview carries the text's language, as the public page does.
      t.preview.lang = block.dataset.text === 'translation' ? translationLang(p) : p.lang.value;
      t.preview.innerHTML = html;
    } else {
      t.preview.innerHTML = '<p class="admin-muted">Nothing to preview yet.</p>';
    }
  } catch (error) {
    t.preview.textContent = error instanceof Error ? error.message : 'The preview could not be rendered.';
  }
}

function closePreview(block) {
  const t = textParts(block);
  t.preview.classList.add('hidden');
  t.preview.replaceChildren();
  t.preview.removeAttribute('lang');
  t.previewButton.setAttribute('aria-expanded', 'false');
  if (t.previewButton.dataset.label) t.previewButton.textContent = t.previewButton.dataset.label;
}

// Shown once the text is past three quarters of the limit, so it stays quiet normally. Over
// the limit the words say so, not only the colour (#462: a theme may give errors the warning
// colour). The textarea is described by it; no live region, or every keystroke would speak.
function renderSize(t) {
  const bytes = markdownBytes(t.markdown.value);
  const near = bytes >= MARKDOWN_MAX_BYTES * 0.75;
  const over = bytes > MARKDOWN_MAX_BYTES;
  t.size.classList.toggle('hidden', !near);
  t.size.textContent = !near ? ''
    : over ? `${kilobytes(bytes)} of ${kilobytes(MARKDOWN_MAX_BYTES)}: too long. Shorten it before saving.`
      : `${kilobytes(bytes)} of ${kilobytes(MARKDOWN_MAX_BYTES)} used.`;
  t.size.classList.toggle('policy-size-over', over);
}

function kilobytes(bytes) {
  return `${Math.ceil(bytes / 1024)} KB`;
}

function validationError(p, source) {
  if (source === 'hosted' && p.main.markdown.value.trim() === '') {
    return { message: 'Write the text first, or choose None.', focus: p.main.markdown };
  }
  for (const t of [p.main, p.translation]) {
    if (source === 'hosted' && markdownBytes(t.markdown.value) > MARKDOWN_MAX_BYTES) {
      return { message: `The text is too long: ${kilobytes(markdownBytes(t.markdown.value))} of at most ${kilobytes(MARKDOWN_MAX_BYTES)}. Shorten it, or link to a page you host elsewhere.`, focus: t.markdown };
    }
  }
  if (source === 'external') {
    let url = null;
    try {
      url = new URL(p.url.value.trim());
    } catch {
      url = null;
    }
    if (!url || url.protocol !== 'https:') {
      return { message: 'Enter the full address of the page, starting with https://.', focus: p.url };
    }
  }
  return null;
}

async function save(form) {
  const p = parts(form);
  const source = p.source();
  const before = saved[p.kind] ?? { source: 'none' };
  p.error.textContent = '';
  const invalid = validationError(p, source);
  if (invalid) {
    p.error.textContent = invalid.message;
    invalid.focus.focus();
    return;
  }
  const material = p.versioned && source !== 'none' && (before.source === 'none' || p.material());
  const translated = p.translation.markdown.value.trim() === ''
    ? null
    : { lang: translationLang(p), markdown: p.translation.markdown.value };
  p.submit.disabled = true;
  try {
    saved[p.kind] = await saveAdminPolicy(p.kind, {
      source,
      markdown: p.main.markdown.value,
      url: p.url.value.trim(),
      lang: p.lang.value,
      translation: translated,
      material,
      changeSummary: p.summaryInput?.value.trim() ?? '',
    });
    fill(form, saved[p.kind]);
    toast(savedMessage(p.kind, source, material));
  } catch (error) {
    p.error.textContent = error instanceof Error ? error.message : 'Saving didn’t work. Try again.';
  } finally {
    p.submit.disabled = false;
  }
}

function savedMessage(kind, source, material) {
  if (source === 'none') return `${TITLES[kind]} removed.`;
  if (kind === 'rules') return material ? 'Community rules published. Members will be asked to agree.' : 'Community rules updated.';
  if (kind === 'privacy') return material ? 'Privacy policy published. Members will be told about it.' : 'Privacy policy updated.';
  return `${TITLES[kind]} saved.`;
}

function toast(message) {
  const region = document.getElementById('toast-region');
  if (!region) return;
  const item = document.createElement('div');
  item.className = 'toast';
  item.textContent = message;
  region.append(item);
  window.setTimeout(() => item.remove(), 5000);
}
