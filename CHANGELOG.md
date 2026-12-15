# [0.4.0](https://github.com/Automattic/newspack-lite-site/compare/v0.3.0...v0.4.0) (2026-12-15)


### Bug Fixes

* align the RSS import sections with the feeds list (DSGNEWS-280) ([#37](https://github.com/Automattic/newspack-lite-site/issues/37)) ([64a1e66](https://github.com/Automattic/newspack-lite-site/commit/64a1e66205300377197cff9cb82f521f2f3d2240))
* **archive:** list a sticky post once, and let the filters hold ([7bc8a0a](https://github.com/Automattic/newspack-lite-site/commit/7bc8a0abd75ca339b9969a1cf57e5e63bce9fcfb))
* **cache:** drop the cached lite pages when settings change ([#68](https://github.com/Automattic/newspack-lite-site/issues/68)) ([8fa20f7](https://github.com/Automattic/newspack-lite-site/commit/8fa20f7ee7cf8a6994e7a36a5c58741d79d93d9d))
* **content:** give a bare image a placeholder instead of dropping it ([ea65490](https://github.com/Automattic/newspack-lite-site/commit/ea6549009083bd07aab9b4eef35e29635dab53ed))
* **content:** keep tables, and answer empty lite addresses with a page ([e24aab8](https://github.com/Automattic/newspack-lite-site/commit/e24aab8f749feb822c2f2d1f2ec16cd847c00ef1))
* **content:** link the address an unresolved embed leaves ([7bb1f8a](https://github.com/Automattic/newspack-lite-site/commit/7bb1f8a2b0dd13981598a51a4207de41af121501))
* **content:** read an embed address before wptexturize rewrites it ([6fe0cde](https://github.com/Automattic/newspack-lite-site/commit/6fe0cdeb363a70d00c82cc1365c86d48b9e51f62))
* **content:** stash an embed address so nothing can rewrite it ([d95e89e](https://github.com/Automattic/newspack-lite-site/commit/d95e89ec1844cb7002d2d2c8edfbe23e2354ab8d))
* find the block theme accent color by slug (NEWS-3647) ([#65](https://github.com/Automattic/newspack-lite-site/issues/65)) ([2e5d154](https://github.com/Automattic/newspack-lite-site/commit/2e5d15432d777d5a3125eaf6666265b602476ab9))
* hide Lite Site addresses until it has been turned on (NPPM-3911) ([#56](https://github.com/Automattic/newspack-lite-site/issues/56)) ([a54b667](https://github.com/Automattic/newspack-lite-site/commit/a54b667919d6859f38e4645c5ffd40e130d5d0c3))
* keep custom CSS intact and apply it to the offline page (NPPM-3909) ([#55](https://github.com/Automattic/newspack-lite-site/issues/55)) ([3d12046](https://github.com/Automattic/newspack-lite-site/commit/3d120464dfec77588f24a9d1466e1f766f5db14d))
* keep imported RSS entries out of search engines (NPPM-3910) ([#54](https://github.com/Automattic/newspack-lite-site/issues/54)) ([44ee656](https://github.com/Automattic/newspack-lite-site/commit/44ee65601e6bf11f8572e5cd0ae6b6d63483ed38))
* quote the Lite Site body font in its styles ([#46](https://github.com/Automattic/newspack-lite-site/issues/46)) ([f0de459](https://github.com/Automattic/newspack-lite-site/commit/f0de459c0d5dcf29e7b55cc97e6e650fcda441dc))
* require PHP 8.0 (NPPM-3908) ([#52](https://github.com/Automattic/newspack-lite-site/issues/52)) ([5e411b9](https://github.com/Automattic/newspack-lite-site/commit/5e411b93366acda027f696fdab240eae3286d0fc))
* **rss:** schedule the first import ahead, and add Import Now ([d5f69a1](https://github.com/Automattic/newspack-lite-site/commit/d5f69a1cc26f9d3a5b1e35e837b1efe304a2d59a))
* **settings:** answer every refused Posts per Page in plain words ([4cb26f9](https://github.com/Automattic/newspack-lite-site/commit/4cb26f96573fd34b0cfeb6b5d95df82429d02d85))
* **settings:** say what to enter when Posts per Page is refused ([58df8a0](https://github.com/Automattic/newspack-lite-site/commit/58df8a09fd5d169296534def78ec81204d32830f))
* show failed items in the last import result (NPPM-3913) ([#53](https://github.com/Automattic/newspack-lite-site/issues/53)) ([2f9eefb](https://github.com/Automattic/newspack-lite-site/commit/2f9eefbac8326d4616527c4318cacd3bfd46e0a3))
* show RSS import run times in the site's date format (DSGNEWS-281) ([#34](https://github.com/Automattic/newspack-lite-site/issues/34)) ([e6ae59b](https://github.com/Automattic/newspack-lite-site/commit/e6ae59b9e50418a8d3936f96b9396ddcca180823))
* use the WordPress empty state on the RSS feeds screen (DSGNEWS-284) ([#45](https://github.com/Automattic/newspack-lite-site/issues/45)) ([b68f643](https://github.com/Automattic/newspack-lite-site/commit/b68f643bf0cd3426466b69b915521d66148813a1))


### Features

* **content:** keep internal links on the Lite Site ([#73](https://github.com/Automattic/newspack-lite-site/issues/73)) ([b5d6a1b](https://github.com/Automattic/newspack-lite-site/commit/b5d6a1b84a05a45ada6d2bc7f6c753fd9166b0e8))
* guide empty RSS Entries and Feeds screens to add a feed (DSGNEWS-284) ([#42](https://github.com/Automattic/newspack-lite-site/issues/42)) ([1c96463](https://github.com/Automattic/newspack-lite-site/commit/1c9646392dd77d36b2f5c2d3f3146a078d45e26c))
* inherit the block theme global styles in Lite Site (NEWS-3716) ([#66](https://github.com/Automattic/newspack-lite-site/issues/66)) ([bcf178b](https://github.com/Automattic/newspack-lite-site/commit/bcf178bbee3b5f459a318f3cd2075dd5dfe5bbdc))
* list RSS entries in DataViews and refresh the admin screens ([#38](https://github.com/Automattic/newspack-lite-site/issues/38)) ([62f1d83](https://github.com/Automattic/newspack-lite-site/commit/62f1d83b1136a797b50ea120a80e055f492e5da1))
* manage RSS feeds from one list with an edit drawer (DSGNEWS-280) ([#41](https://github.com/Automattic/newspack-lite-site/issues/41)) ([29c8285](https://github.com/Automattic/newspack-lite-site/commit/29c82856f59260efe839adc096d96af32c39b385))
* merge RSS Entries and Feeds into one RSS screen (DSGNEWS-284) ([#44](https://github.com/Automattic/newspack-lite-site/issues/44)) ([93155ff](https://github.com/Automattic/newspack-lite-site/commit/93155ff1f8f98c19fbffa520e856563400dff11e))
* pass Plugin Check ([#40](https://github.com/Automattic/newspack-lite-site/issues/40)) ([0df0e6c](https://github.com/Automattic/newspack-lite-site/commit/0df0e6c2c804aa6f5b710ed985eff5ec99292894))
* show failing RSS feeds as Error and add retry (DSGNEWS-280) ([#43](https://github.com/Automattic/newspack-lite-site/issues/43)) ([262aeb5](https://github.com/Automattic/newspack-lite-site/commit/262aeb5a3b0d39e0105426d2e0acae38187e6c86))
* **single:** show a notice for a password-protected post ([#72](https://github.com/Automattic/newspack-lite-site/issues/72)) ([d383344](https://github.com/Automattic/newspack-lite-site/commit/d38334442e9faca8d3c58d056c991ecbe260449d))
* use the Newspack header and status in the feeds list (DSGNEWS-280) ([#36](https://github.com/Automattic/newspack-lite-site/issues/36)) ([89b963e](https://github.com/Automattic/newspack-lite-site/commit/89b963e8f3c9c569bc4963d312fcde5159dfefa6))

# [0.3.0](https://github.com/Automattic/newspack-lite-site/compare/v0.2.0...v0.3.0) (2026-11-12)


### Features

* New release ([#39](https://github.com/Automattic/newspack-lite-site/issues/39)) ([586b27e](https://github.com/Automattic/newspack-lite-site/commit/586b27e6f237271fde9fbdfd886b8e237ad7e462)), closes [#34](https://github.com/Automattic/newspack-lite-site/issues/34) [#35](https://github.com/Automattic/newspack-lite-site/issues/35) [#36](https://github.com/Automattic/newspack-lite-site/issues/36) [#37](https://github.com/Automattic/newspack-lite-site/issues/37) [#38](https://github.com/Automattic/newspack-lite-site/issues/38) [#40](https://github.com/Automattic/newspack-lite-site/issues/40)
* trigger release ([eedfd7e](https://github.com/Automattic/newspack-lite-site/commit/eedfd7e05964fdce787c977d539121192ca9d0f3))

# [0.2.0](https://github.com/Automattic/newspack-lite-site/compare/v0.1.0...v0.2.0) (2026-10-14)


### Bug Fixes

* harden lite page rendering and caching ([#20](https://github.com/Automattic/newspack-lite-site/issues/20)) ([7327f6f](https://github.com/Automattic/newspack-lite-site/commit/7327f6f05e0fad45c6359fe169fe646b16800cf8))
* keep cached lite pages independent of the request that fills them ([#26](https://github.com/Automattic/newspack-lite-site/issues/26)) ([8ebec0a](https://github.com/Automattic/newspack-lite-site/commit/8ebec0a92ce64c29ab6c51c9972163eaeb1a94e0))
* keep password-protected posts out of the lite page cache ([#25](https://github.com/Automattic/newspack-lite-site/issues/25)) ([086a971](https://github.com/Automattic/newspack-lite-site/commit/086a971566825ba801558d7a1f9ffb7ae3adecb7))
* serve and refresh the right cached lite page for non-Latin slugs ([#24](https://github.com/Automattic/newspack-lite-site/issues/24)) ([b8bf6b4](https://github.com/Automattic/newspack-lite-site/commit/b8bf6b4bdd6fdcb344a99ee789c0f46dec4a395b))
* show a post's lite page as soon as it is published ([#27](https://github.com/Automattic/newspack-lite-site/issues/27)) ([702591d](https://github.com/Automattic/newspack-lite-site/commit/702591d0ec721aafa7127ce76726d1a8ccd0009f))
* stop serving a moved or unpublished post at its old lite URL ([#30](https://github.com/Automattic/newspack-lite-site/issues/30)) ([18bccb9](https://github.com/Automattic/newspack-lite-site/commit/18bccb972634b3502aed3788273213eccc0f559d))
* stop serving deleted posts and moved subpages at old lite URLs ([#29](https://github.com/Automattic/newspack-lite-site/issues/29)) ([b2a33c3](https://github.com/Automattic/newspack-lite-site/commit/b2a33c3861d01f14252b0ac5bf44784344cdd001))


### Features

* let plugins extend the lite content allowlist ([#22](https://github.com/Automattic/newspack-lite-site/issues/22)) ([f1e8210](https://github.com/Automattic/newspack-lite-site/commit/f1e82102200d3f22724db3ff077b2915f0f8f228))

# [0.1.0](https://github.com/Automattic/newspack-lite-site/compare/v0.0.0...v0.1.0) (2026-08-11)


### Bug Fixes

* use supported GitHub Actions Dependabot cooldown config ([9fa661e](https://github.com/Automattic/newspack-lite-site/commit/9fa661ed64b2f572c561fae362ec525141c7e4cb))


### Features

* documentation and playground/blueprint upgrades ([#14](https://github.com/Automattic/newspack-lite-site/issues/14)) ([e7609d6](https://github.com/Automattic/newspack-lite-site/commit/e7609d604dae02474e4ac1b8d4b3bf8132da554c))
* initial implementation ([#7](https://github.com/Automattic/newspack-lite-site/issues/7)) ([a1f7b1c](https://github.com/Automattic/newspack-lite-site/commit/a1f7b1c80714cc41bf3c9608263346220097b43f))
