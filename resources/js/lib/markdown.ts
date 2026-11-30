import DOMPurify from 'dompurify';
import { marked } from 'marked';

marked.setOptions({
    gfm: true,
    breaks: true,
});

const TABLE_RE = /<table\b[\s\S]*?<\/table>/gi;

const ISSUE_REF_RE = /\b([A-Z][A-Z0-9]*-\d+)\b/g;
const TAG_SPLIT_RE = /(<[^>]+>)/;
const CODE_OPEN_RE = /^<(code|pre)\b/i;
const CODE_CLOSE_RE = /^<\/(code|pre)>/i;

/**
 * Wrap LAM-XXX style identifiers in inline placeholders that <MarkdownContent>
 * later substitutes with hover-card-aware components. Skips `<code>` / `<pre>`
 * regions so identifiers inside code blocks render as plain text.
 */
function wrapIssueRefs(html: string): string {
    const parts = html.split(TAG_SPLIT_RE);
    let inCode = 0;
    let i = 0;

    return parts
        .map((part) => {
            const isTag = i++ % 2 === 1;

            if (isTag) {
                if (CODE_OPEN_RE.test(part)) {
                    inCode++;
                }

                if (CODE_CLOSE_RE.test(part)) {
                    inCode = Math.max(0, inCode - 1);
                }

                return part;
            }

            if (inCode > 0) {
                return part;
            }

            return part.replace(ISSUE_REF_RE, '<<ISSUE-REF:$1>>');
        })
        .join('');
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

export function renderMarkdown(source: string | null | undefined): string {
    if (!source) {
        return '';
    }

    const preprocessed = source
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

    return wrapIssueRefs(enabledTasks);
}
