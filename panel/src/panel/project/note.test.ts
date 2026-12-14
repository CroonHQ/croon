import { describe, expect, it } from 'vitest'
import { renderMarkdown } from './note'

describe('renderMarkdown', () => {
  it('renders headings, emphasis, lists, and links', () => {
    const html = renderMarkdown(
      '## Hello\n\nPublish **before noon**.\n\n- one\n- two\n\n[Guide](https://example.com)',
    )

    expect(html).toContain('<h2>Hello</h2>')
    expect(html).toContain('<strong>before noon</strong>')
    expect(html).toContain('<li>one</li>')
    expect(html).toContain(
      '<a href="https://example.com" target="_blank" rel="noopener noreferrer">Guide</a>',
    )
  })

  it('removes scripts and event handlers', () => {
    const html = renderMarkdown(
      '<script>alert(1)</script>\n\n<p onclick="alert(1)">Hi</p><img src=x onerror="alert(1)">',
    )

    expect(html).not.toMatch(/script|onclick|onerror|<img/i)
    expect(html).toContain('Hi')
  })

  it('removes links that would run code', () => {
    const html = renderMarkdown(
      '[click](javascript:alert(1)) <a href="JaVaScRiPt:alert(1)">x</a> [data](data:text/html,hi)',
    )

    expect(html).not.toMatch(/javascript:|data:/i)
  })

  it('keeps addresses on the same site, anchors, and email links in the same tab', () => {
    const html = renderMarkdown(
      '[Models](/admin/models) [Top](#top) [Mail](mailto:team@example.com)',
    )

    expect(html).toContain('<a href="/admin/models">Models</a>')
    expect(html).toContain('<a href="#top">Top</a>')
    expect(html).toContain('<a href="mailto:team@example.com">Mail</a>')
  })

  it('removes attributes that would load or send to another server', () => {
    const html = renderMarkdown(
      [
        '<table background="https://tracker.example/p.gif"><tr><td background="https://tracker.example/q.gif">x</td></tr></table>',
        '<video poster="https://tracker.example/v.png"></video>',
        '<img srcset="https://tracker.example/s.png 1x">',
        '<svg><a xlink:href="https://tracker.example/l">l</a></svg>',
        '<form action="https://tracker.example/f"><button formaction="https://tracker.example/b">b</button></form>',
        '<p style="background:url(https://tracker.example/c.png)">styled</p>',
      ].join('\n\n'),
    )

    expect(html).not.toMatch(
      /tracker\.example|background=|poster=|srcset=|xlink:href=|action=|style=/i,
    )
    expect(html).toContain('<td>x</td>')
    expect(html).toContain('styled')
  })
})
