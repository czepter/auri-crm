<script setup lang="ts">
import { ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import DocumentEditor from '@/admin/components/templates/DocumentEditor.vue'
import { sanitizeInline } from '@/admin/documents/blocks/sanitizeInline'
import { serialize } from '@/admin/documents/blocks/serialize'
import type { EditorBlock, EditorDocument, PaletteEntry } from '@/admin/documents/blocks/types'

// #480: Einleitung und Schluss von Angebot und Rechnung. Gespeichert wird das
// HTML, das serialize() daraus macht; die Blöcke entstehen beim Öffnen wieder
// aus diesem HTML, damit kein zweites Feld neben dem Text mitgeführt wird.
const model = defineModel<string>({ required: true })

// Ohne Empfänger gibt es keinen Namen, den ein Platzhalter zeigen könnte.
const props = defineProps<{ bare?: boolean }>()

type LetterEditor = { palette: PaletteEntry[]; mergeFields: { path: string; sample: string }[] }

// Einmal gelesen: die geteilte Prop kommt mit jeder Antwort neu, und eine neue
// Palette baut den Editor neu — beim Autosave verlöre das den Cursor.
const { palette, mergeFields } = usePage().props.letterEditor as LetterEditor
const samples = Object.fromEntries(mergeFields.map((field) => [field.path, field.sample]))

function chips(html: string): string {
  return html.replace(/\{\{\s*([\w.]+)\s*\}\}/g, (_match, path: string) =>
    `<span class="doc-mf" data-mf="${path}">${props.bare && path === 'contact.name' ? 'Empfänger' : (samples[path] ?? path)}</span>`)
}

function escapeText(text: string): string {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}

function toBlocks(html: string): EditorDocument {
  const body = new DOMParser().parseFromString(html, 'text/html').body
  const blocks: EditorBlock[] = []

  for (const node of Array.from(body.childNodes)) {
    if (node.nodeType === Node.TEXT_NODE) {
      if (node.textContent?.trim()) blocks.push({ type: 'paragraph', data: { text: chips(escapeText(node.textContent)) } })
      continue
    }

    if (node.nodeType !== Node.ELEMENT_NODE) continue

    const element = node as HTMLElement
    const tag = element.tagName.toLowerCase()

    if (['script', 'style', 'noscript', 'noembed', 'noframes', 'template', 'iframe', 'object', 'embed', 'form', 'img', 'svg', 'math'].includes(tag)) continue

    if (/^h[1-3]$/.test(tag)) {
      blocks.push({ type: 'header', data: { text: chips(sanitizeInline(element.innerHTML)), level: Number(tag[1]) } })
    } else if (tag === 'ul' || tag === 'ol') {
      blocks.push({
        type: 'list',
        data: {
          style: tag === 'ol' ? 'ordered' : 'unordered',
          items: Array.from(element.children).map((item) => ({ content: chips(sanitizeInline(item.innerHTML)), meta: {}, items: [] })),
        },
      })
    } else if (tag === 'blockquote') {
      blocks.push({
        type: 'quote',
        data: {
          text: chips(sanitizeInline(element.querySelector('p')?.innerHTML ?? element.innerHTML)),
          caption: chips(sanitizeInline(element.querySelector('cite')?.innerHTML ?? '')),
        },
      })
    } else if (tag === 'hr') {
      blocks.push({ type: 'delimiter', data: {} })
    } else {
      blocks.push({ type: 'paragraph', data: { text: chips(sanitizeInline(element.innerHTML)) } })
    }
  }

  return { blocks }
}

const doc = ref<EditorDocument>(toBlocks(model.value))

watch(doc, (value) => {
  model.value = serialize(value, 'print')
})
</script>

<template>
  <!-- Das Werkzeugmenü ragt über das Feld hinaus; ohne eigenen Stapel läge das nächste Feld darüber. -->
  <div class="relative isolate rounded-md border border-border px-3 py-2 focus-within:z-10">
    <DocumentEditor v-model="doc" :palette="palette" :merge-fields="mergeFields" :min-height="60" narrow />
  </div>
</template>
