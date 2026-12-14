/**
 * The WordPress languages the panel offers, in legacy order; the label of each is `languages.<code>` (37 entries). The codes are WordPress
 * locales (`pl_PL`), except `en`: WordPress itself calls English `en_US` (see `localeForWordpress`). Used by the onboarding form and by
 * the site language row of the details page.
 */
export const WP_LANGUAGES: readonly string[] = [
  'en', 'ar', 'sq', 'bg_BG', 'ca', 'zh_CN', 'zh_TW', 'hr', 'cs_CZ', 'da_DK', 'nl_NL', 'fi', 'fr_FR', 'de_DE', 'el', 'he_IL', 'hu_HU',
  'id_ID', 'it_IT', 'ja', 'ko_KR', 'nb_NO', 'fa_IR', 'pl_PL', 'pt_PT', 'pt_BR', 'ro_RO', 'ru_RU', 'sl_SI', 'sk_SK', 'es_ES', 'sv_SE',
  'th', 'tr_TR', 'uk', 'vi', 'zh_HK',
]

/** The locale WordPress takes for a code of the list: only `en` differs (`en_US`). */
export function localeForWordpress (code: string): string {
  return code === 'en' ? 'en_US' : code
}

/** The code of the list for the `WPLANG` option of a site: empty and `en_US` are English, any other value is kept as it is. */
export function languageFromOption (value: string | null | undefined): string {
  const locale = (value ?? '').trim()
  return locale === '' || locale === 'en_US' ? 'en' : locale
}
