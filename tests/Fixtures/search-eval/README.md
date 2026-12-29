# Search quality set

Fictional notes of a bakery (`notes/`) and 30 Portuguese questions (`questions.json`), measured by
`tests/Feature/SearchQualityTest.php` in `jt test` and `jt ci`. The table with the position of each
note goes to `storage/logs/search-quality.txt` (full text) and `search-quality-hybrid.txt`.

`embeddings.json` holds the vectors of these notes and questions from `intfloat/multilingual-e5-small`
(MIT), one signed byte per dimension, so the hybrid search is measured without a provider. After a
change to the notes, the questions or the `Chunker`, record them again: serve a multilingual model
behind an OpenAI-compatible `/embeddings` endpoint and run the test with
`SEARCH_EVAL_EMBEDDINGS_URL` and `SEARCH_EVAL_EMBEDDINGS_MODEL` set. The file is rewritten.

Each question has a `kind`, the `notes` that answer it (any of them counts), and the `answer` text
the snippet must show:

- `curto`: terms under three characters and versions
- `palavras`: the words of the note
- `sem acento`: the same, typed without accents
- `pergunta`: a full question
- `outras palavras`: other words for the same thing; full text misses some of these on purpose

Many notes mention the same subjects without answering, so the right one has to win. Add questions as
people would ask them, before looking at the result, and use no real data.
