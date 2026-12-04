import DOMPurify from 'dompurify';
import { marked } from 'marked';

marked.setOptions({
    gfm: true,
    breaks: true,
});

const TABLE_RE = /<table\b[\s\S]*?<\/table>/gi;

const ISSUE_REF_RE = /\b([A-Z][A-Z0-9]*-\d+)\b/g;

// Issue references are marked with two private-use characters, so the
// marker survives HTML serialisation untouched and can never be confused
// with markup. They are stripped from the source first: nobody can smuggle
// a marker into an attribute and make <MarkdownContent> split a tag open.
const REF_OPEN = '';
const REF_CLOSE = '';
const REF_CHARS_RE = /[]/g;

export const ISSUE_REF_MARKER_RE = /([A-Z][A-Z0-9]*-\d+)/g;

/**
 * Mark LAM-XXX style identifiers that <MarkdownContent> later swaps for
 * hover cards. Works on the sanitised DOM's text nodes, never on the HTML
 * string, so an identifier inside an attribute is left alone, and skips
 * `<code>` / `<pre>` so identifiers in code render as plain text.
 */
function wrapIssueRefs(html: string): string {
    const template = document.createElement('template');
    template.innerHTML = html;

    const walker = document.createTreeWalker(
        template.content,
        NodeFilter.SHOW_TEXT,
    );
    const texts: Text[] = [];

    while (walker.nextNode()) {
        const node = walker.currentNode as Text;

        if (!node.parentElement?.closest('code, pre')) {
            texts.push(node);
        }
    }

    for (const node of texts) {
        node.data = node.data.replace(
            ISSUE_REF_RE,
            `${REF_OPEN}$1${REF_CLOSE}`,
        );
    }

    return template.innerHTML;
}

/**
 * repo stores inline issue references in descriptions as
 *   <issue id="UUID">LAM-128</issue>
 * Strip the wrapper before markdown parsing so the inner identifier is left
 * as a plain LAM-XXX token that wrapIssueRefs() then tags as a hover-card ref.
 */
const REPO_ISSUE_TAG_RE = /<issue\b[^>]*>([A-Z][A-Z0-9]*-\d+)<\/issue>/g;

/**
 * Defensive scrub for the repo-MCP truncation marker that may appear in
 * imported descriptions. We never want to surface it in the UI.
 */
const TRUNCATION_MARKER_RE =
    /\s*\(truncated,\s*use\s*`?get_(?:issue|project)`?\s*for\s*full\s*description\)\s*/gi;

// Descriptions and comments are written by any member (and by MCP tokens),
// so the rendered HTML goes through DOMPurify before it reaches v-html.
// The default URI policy drops javascript:/data: links; on top of that we
// forbid embeds/forms and make external links open safely.
DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A' && node.getAttribute('href')) {
        node.setAttribute('target', '_blank');
        node.setAttribute('rel', 'noopener noreferrer nofollow');
    }

    if (node.tagName === 'INPUT' && node.getAttribute('type') !== 'checkbox') {
        node.remove();
    }
});

export function sanitizeHtml(html: string): string {
    return DOMPurify.sanitize(html, {
        USE_PROFILES: { html: true },
        FORBID_TAGS: [
            'style',
            'form',
            'button',
            'textarea',
            'select',
            'iframe',
            'object',
            'embed',
            'svg',
            'math',
        ],
        FORBID_ATTR: ['style'],
    });
}

export function renderMarkdown(
    source: string | null | undefined,
    { issueRefs = true }: { issueRefs?: boolean } = {},
): string {
    if (!source) {
        return '';
    }

    const preprocessed = source
        .replace(REF_CHARS_RE, '')
        .replace(TRUNCATION_MARKER_RE, '')
        .replace(REPO_ISSUE_TAG_RE, '$1');
    const html = marked.parse(preprocessed, { async: false }) as string;
    const sanitized = sanitizeHtml(html);

    const withTables = sanitized.replace(
        TABLE_RE,
        (match) => `<div class="overflow-x-auto">${match}</div>`,
    );

    // marked emits task-list checkboxes as `<input type="checkbox" disabled>`.
    // Strip the disabled attribute so MarkdownContent can wire click handlers.
    const enabledTasks = withTables.replace(
        /<input([^>]*?)\s+disabled(\s|=|>)/gi,
        '<input$1$2',
    );

    return issueRefs ? wrapIssueRefs(enabledTasks) : enabledTasks;
}
