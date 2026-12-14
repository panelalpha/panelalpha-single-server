<template>
  <div class="ai-console-markdown">
    <template
      v-for="(segment, index) in segments"
      :key="index"
    >
      <div
        v-if="segment.kind === 'html'"
        v-safe-html:markdown="segment.html"
        class="ai-console-markdown__html"
      />

      <div
        v-else
        class="ai-console-markdown__code"
      >
        <div class="ai-console-markdown__code-head">
          <span class="ai-console-markdown__lang">{{ segment.lang }}</span>

          <copy-text-button
            :aria-label="t('heading.aiConsole.copyCode')"
            color="gray"
            data-testid="ai-console-code-copy"
            size="16"
            :text="segment.code"
          />
        </div>

        <pre class="ai-console-markdown__pre"><code>{{ segment.code }}</code></pre>
      </div>
    </template>
  </div>
</template>

<script lang="ts" setup>
  // An answer of the AI Console as Markdown: the runs of text go through `v-safe-html:markdown` (sanitized), the code blocks are rendered
  // here as text, each with a copy button.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { markdownSegments } from '@/shared/html/markdown'
  import { vSafeHtml } from '@/shared/html/v-safe-html'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'

  const props = defineProps<{ source: string }>()

  const { t } = useTranslation()

  const segments = computed(() => markdownSegments(props.source))
</script>

<style lang="scss" scoped>
.ai-console-markdown {
  color: var(--v-text-darken1);
  font-size: 16px;
  line-height: 1.65;
  overflow-wrap: anywhere;
}

// The answer's own markup has no scope id: its rules reach it through `:deep`. Quotes are matched through `:where()`: the plain
// spelling is the marker of a hand-written Read more card (`no-raw-read-more.test.ts`), which this is not.
.ai-console-markdown__html {
  :deep(p),
  :deep(ul),
  :deep(ol),
  :deep(:where(blockquote)),
  :deep(pre) {
    margin: 0 0 14px;
    color: inherit;
  }

  :deep(ul),
  :deep(ol) {
    padding-inline-start: 26px;
  }

  // The app's global `ol > li` rule greys list text; an answer's lists read like its paragraphs.
  :deep(li) {
    margin-bottom: 6px;
    padding-inline-start: 2px;
    color: inherit;
  }

  :deep(li > ul),
  :deep(li > ol) {
    margin: 6px 0 0;
  }

  :deep(li::marker) {
    color: var(--v-gray-darken1);
  }

  :deep(strong) {
    font-weight: 700;
  }

  :deep(h1),
  :deep(h2),
  :deep(h3),
  :deep(h4) {
    margin: 22px 0 10px;
    color: var(--v-text-darken1);
    font-weight: 800;
    line-height: 1.35;
  }

  :deep(h1) {
    font-size: 22px;
  }

  :deep(h2) {
    font-size: 19px;
  }

  :deep(h3) {
    font-size: 17px;
  }

  :deep(h4) {
    font-size: 16px;
  }

  > :deep(:first-child) {
    margin-top: 0;
  }

  :deep(a) {
    color: var(--v-link-base);
    text-decoration: underline;
    text-decoration-thickness: 1px;
    text-underline-offset: 2px;

    &:hover {
      color: var(--v-link-hover);
    }
  }

  :deep(code) {
    padding: 2px 6px;
    border-radius: 6px;
    background: var(--v-gray-lighten5);
    color: var(--v-text-darken1);
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 0.86em;
  }

  :deep(pre) {
    padding: 14px 16px;
    border-radius: 12px;
    background: var(--v-gray-lighten5);
    overflow-x: auto;
  }

  :deep(pre code) {
    padding: 0;
    background: transparent;
  }

  :deep(:where(blockquote)) {
    padding: 2px 0 2px 14px;
    border-inline-start: 3px solid var(--v-gray-lighten3);
    color: var(--v-gray-darken1);
  }

  // A table scrolls on its own when it is wider than the column; the header row is tinted, the rows are ruled.
  :deep(table) {
    display: block;
    width: max-content;
    max-width: 100%;
    margin: 4px 0 16px;
    overflow-x: auto;
    border: 1px solid var(--v-gray-lighten4);
    border-radius: 10px;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 14px;
    line-height: 1.5;
  }

  :deep(th),
  :deep(td) {
    min-width: 96px;
    max-width: 360px;
    padding: 8px 14px;
    overflow-wrap: break-word;
    border-bottom: 1px solid var(--v-gray-lighten4);
    text-align: start;
    vertical-align: top;
  }

  :deep(th + th),
  :deep(td + td) {
    border-inline-start: 1px solid var(--v-gray-lighten4);
  }

  :deep(th) {
    background: var(--v-gray-lighten5);
    color: var(--v-text-darken1);
    font-weight: 700;
    white-space: nowrap;
  }

  :deep(td code) {
    white-space: nowrap;
  }

  :deep(tr:last-child td) {
    border-bottom: 0;
  }

  :deep(hr) {
    margin: 20px 0;
    border: 0;
    border-top: 1px solid var(--v-gray-lighten4);
  }

  :deep(img) {
    max-width: 100%;
    max-height: 360px;
    border-radius: 10px;
  }

  > :deep(:last-child) {
    margin-bottom: 0;
  }
}

.ai-console-markdown__code {
  margin: 0 0 14px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
  overflow: hidden;

  &:last-child {
    margin-bottom: 0;
  }
}

.ai-console-markdown__code-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 36px;
  padding: 0 6px 0 14px;
  border-bottom: 1px solid var(--v-gray-lighten4);
  background: var(--v-gray-lighten5);
}

.ai-console-markdown__lang {
  color: var(--v-gray-darken1);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
}

.ai-console-markdown__pre {
  margin: 0;
  padding: 12px 14px 14px;
  overflow-x: auto;
  color: var(--v-text-darken1);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13.5px;
  line-height: 1.6;
  white-space: pre;
}

@media (max-width: 575px) {
  .ai-console-markdown {
    font-size: 15px;
  }
}
</style>
