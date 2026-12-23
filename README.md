<p align="center"><img src="assets/icon/icon-256x256.png" width="128" height="128" alt="W3PIE Newsletter icon: a newspaper with an antenna"></p>

# W3PIE Newsletter

A WordPress plugin for [w3pie.org](https://w3pie.org/) that turns the club's monthly newsletter, written in Word, into a normal WordPress post: real headings, a linked contents list, pictures in the Media Library and tables that fit a phone. Search engines read it as text, and it's easy to read on a small screen.

Each month the editor does one thing: **Posts > Import Newsletter**, choose the `.docx`, press **Import**. The post is saved as a draft to look over (or published straight away, if you choose that in the settings).

## What the import does

- **Title and address** from the front page: "W3PIE NEWSLETTER / DECEMBER 2026" becomes the post *W3PIE Newsletter – December 2026* at `/w3pie-newsletter-december-2026/`, in the *News Letters* category, tagged *news-letter*.
- **Contents**: the "In This Month's Issue" list is replaced by a list of links to each section of the post.
- **Headings**: bold lines in capitals ("HOT FLORIDA POTA ACTIVATIONS! – Randy Garletts NR5N"), bold lines with a byline and call sign ("2026 Calendar – Eugene Wilburn, KC3QWK") and Word's own Heading styles become headings. Capitals are changed to title case ("Hot Florida POTA Activations!"), keeping call signs, numbers and ham acronyms. The byline goes on its own line under the heading ("By Randy Garletts NR5N").
- **Pictures** go into the Media Library (each picture once, even if the issue is imported again). A short line under a picture becomes its caption and description. Pictures side by side become a gallery. The first logo on the front page becomes the post's featured image.
- **Tables**: tables set side by side for print (three months across a page) are split into one small table each, in calendar order. Empty spacer columns are dropped. Tables used only for layout are unwrapped. Wide tables scroll sideways on a phone.
- **Quotes** in quote marks with a "– Name" line become quote blocks.
- **Text pasted from a PDF**, broken into one line per paragraph, is joined back into paragraphs.
- **Links** stay links; email addresses and web addresses typed as plain text become links. Email addresses are encoded so spam robots can't easily read them.
- **Excerpt** (the summary search engines and social sites show): the newsletter's tagline plus the list of sections.

Importing the same month again **updates that month's post** instead of making a second one. A post that's already published is only changed when you tick **Replace it**.

Everything becomes ordinary blocks, so anything can be fixed in the block editor before publishing.

## Tips for the Word file

Nothing has to change in how the newsletter is written. A few things help:

- Keep section titles **bold**, either in capitals or with "– Name, CALLSIGN" after them. Word's Heading 1 and Heading 2 styles work too.
- Pictures pasted as **JPEG or PNG** come through. Pictures Word stores as EMF/WMF drawings (some logos) can't be shown on the web; the import says when it leaves one out.
- Save as **.docx** (not the older .doc).

## Settings

On the same screen (administrators only):

- **Post title**: `W3PIE Newsletter – %s`, where `%s` is the month and year.
- **Category**: *News Letters* (the site's own category by that name, or made the first time it's needed) or any other.
- **Tags**: added to every imported post; `news-letter` to start with. Separate several with commas, or leave it empty for none.
- **After importing**: save as a draft (default) or publish right away. Only people who can publish posts can publish.
- **Featured image**: the first logo on the front page, or none.
- **Contents heading**: "In This Issue".
- **Words kept in capitals** when headings are changed to title case.

Who can import: anyone whose account can write posts and upload pictures (Author, Editor, Administrator).

## Command line

With WP-CLI:

```
wp w3pie-newsletter import "W3PIE Newsletter - DEC 2026.docx" --user=admin
wp w3pie-newsletter import issue.docx --replace --publish --user=admin
```

## Installing and updating

1. Download the newest `w3pie-newsletter-<date>.zip` from [Releases](https://github.com/pastorhudson/w3pie-newsletter/releases).
2. In WordPress: **Plugins > Add New Plugin > Upload Plugin**, choose the zip, **Install Now**, **Activate**.

After that, new releases show up on the **Plugins** screen with an **Update now** link, like any other plugin. Each change merged into `main` publishes a dated release (such as `2026.12.22`, then `2026.12.22.2`).

## Development

- `php tests/run.php` runs the tests (PHP only, no WordPress needed).
- `php tools/preview.php issue.docx out/` converts a Word file without WordPress and writes `out/index.html` to look at, plus the post's block markup.
- `docker compose up -d` starts a local WordPress at http://localhost:8080 with this folder as the plugin.
- `python3 tools/build-icons.py` redraws the icons.

## License

MIT
