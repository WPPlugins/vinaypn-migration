<?php
/**
 * Admin page markup. Interactivity lives in assets/js/admin.js.
 *
 * @package VinayPN_Migration
 */

defined( 'ABSPATH' ) || exit;

global $wp_version;
$vpnm_free = VPNM_Storage::free_space();
$vpnm_dir  = wp_normalize_path( VPNM_Storage::dir() );
?>
<div class="vpnm" id="vpnm-app">
	<header class="vpnm-head">
		<div class="vpnm-brand">
			<span class="vpnm-logo" aria-hidden="true">
				<svg viewBox="0 0 40 40" width="40" height="40"><rect width="40" height="40" rx="12" fill="url(#vpnmg)"/><path d="M11 22h13l-4 4m4-4-4-4M29 18H16l4-4m-4 4 4 4" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round" stroke-linejoin="round"/><defs><linearGradient id="vpnmg" x1="0" y1="0" x2="40" y2="40"><stop stop-color="#8E9CF0"/><stop offset="1" stop-color="#7CCBB5"/></linearGradient></defs></svg>
			</span>
			<div>
				<h1><?php esc_html_e( 'VinayPN Migration', 'vinaypn-migration' ); ?></h1>
				<p><?php esc_html_e( 'Move or back up your website. Any size, any host.', 'vinaypn-migration' ); ?></p>
			</div>
		</div>
		<nav class="vpnm-nav" role="tablist">
			<button class="is-active" data-view="home" role="tab"><?php esc_html_e( 'Home', 'vinaypn-migration' ); ?></button>
			<button data-view="move" role="tab"><?php esc_html_e( 'Move this site', 'vinaypn-migration' ); ?></button>
			<button data-view="bring" role="tab"><?php esc_html_e( 'Bring a site here', 'vinaypn-migration' ); ?></button>
			<button data-view="backups" role="tab"><?php esc_html_e( 'Backups', 'vinaypn-migration' ); ?></button>
		</nav>
	</header>

	<div class="vpnm-undo-banner" id="vpnm-undo-banner" hidden>
		<div>
			<strong><?php esc_html_e( 'Import finished.', 'vinaypn-migration' ); ?></strong>
			<span><?php esc_html_e( 'Not what you expected? You can put the previous database back.', 'vinaypn-migration' ); ?></span>
		</div>
		<div class="vpnm-row">
			<button class="vpnm-btn vpnm-btn-ghost" data-action="undo"><?php esc_html_e( 'Undo import', 'vinaypn-migration' ); ?></button>
			<button class="vpnm-btn vpnm-btn-link" data-action="drop-undo"><?php esc_html_e( 'Keep the new site and free the space', 'vinaypn-migration' ); ?></button>
		</div>
	</div>

	<!-- HOME -->
	<section class="vpnm-view is-active" data-view="home">
		<h2 class="vpnm-hello"><?php esc_html_e( 'What would you like to do?', 'vinaypn-migration' ); ?></h2>
		<div class="vpnm-cards">
			<button class="vpnm-card vpnm-card-big" data-go="move">
				<span class="vpnm-icon vpnm-icon-lilac" aria-hidden="true">&#8599;</span>
				<strong><?php esc_html_e( 'Move this site somewhere else', 'vinaypn-migration' ); ?></strong>
				<span><?php esc_html_e( 'Send it straight to the new address, or download one file you can upload anywhere.', 'vinaypn-migration' ); ?></span>
			</button>
			<button class="vpnm-card vpnm-card-big" data-go="bring">
				<span class="vpnm-icon vpnm-icon-mint" aria-hidden="true">&#8601;</span>
				<strong><?php esc_html_e( 'Bring another site into this one', 'vinaypn-migration' ); ?></strong>
				<span><?php esc_html_e( 'Use a key, a file or a link. This site will be replaced by the one you bring in.', 'vinaypn-migration' ); ?></span>
			</button>
			<button class="vpnm-card vpnm-card-big" data-go="backups">
				<span class="vpnm-icon vpnm-icon-peach" aria-hidden="true">&#9729;</span>
				<strong><?php esc_html_e( 'Back up this site', 'vinaypn-migration' ); ?></strong>
				<span><?php esc_html_e( 'Save a copy now or on a schedule, and restore it in one click.', 'vinaypn-migration' ); ?></span>
			</button>
		</div>
		<ul class="vpnm-facts">
			<li><span><?php esc_html_e( 'This site', 'vinaypn-migration' ); ?></span><b><?php echo esc_html( home_url() ); ?></b></li>
			<li><span>WordPress</span><b><?php echo esc_html( $wp_version ); ?></b></li>
			<li><span>PHP</span><b><?php echo esc_html( PHP_VERSION ); ?></b></li>
			<li><span><?php esc_html_e( 'Free disk space', 'vinaypn-migration' ); ?></span><b><?php echo $vpnm_free ? esc_html( size_format( $vpnm_free, 1 ) ) : '—'; ?></b></li>
		</ul>
		<?php if ( is_multisite() ) : ?>
			<p class="vpnm-note vpnm-note-warn"><?php esc_html_e( 'This is a multisite network. VinayPN Migration currently moves single sites only.', 'vinaypn-migration' ); ?></p>
		<?php endif; ?>
	</section>

	<!-- MOVE (export / push) -->
	<section class="vpnm-view" data-view="move">
		<h2><?php esc_html_e( 'Move this site', 'vinaypn-migration' ); ?></h2>
		<p class="vpnm-lead"><?php esc_html_e( 'Pick how you want to move it. Works for a main domain, a subdomain or a subfolder; addresses inside your content are updated for you.', 'vinaypn-migration' ); ?></p>

		<div class="vpnm-choice" role="radiogroup">
			<label class="vpnm-option">
				<input type="radio" name="vpnm-move" value="push" checked>
				<span><strong><?php esc_html_e( 'Send straight to the new site', 'vinaypn-migration' ); ?></strong> <em class="vpnm-pill"><?php esc_html_e( 'Easiest', 'vinaypn-migration' ); ?></em><br>
				<?php esc_html_e( 'No downloading or uploading. The new site needs WordPress with VinayPN Migration installed.', 'vinaypn-migration' ); ?></span>
			</label>
			<label class="vpnm-option">
				<input type="radio" name="vpnm-move" value="file">
				<span><strong><?php esc_html_e( 'Download a file', 'vinaypn-migration' ); ?></strong><br>
				<?php esc_html_e( 'Get one .vpnm file and upload it on the new site whenever you like.', 'vinaypn-migration' ); ?></span>
			</label>
		</div>

		<div class="vpnm-panel" data-move="push">
			<ol class="vpnm-steps">
				<li><?php esc_html_e( 'On the new site, install VinayPN Migration and open “Bring a site here”.', 'vinaypn-migration' ); ?></li>
				<li><?php esc_html_e( 'Copy the key shown there.', 'vinaypn-migration' ); ?></li>
				<li><?php esc_html_e( 'Paste it below.', 'vinaypn-migration' ); ?></li>
			</ol>
			<label class="vpnm-label" for="vpnm-key-in"><?php esc_html_e( 'Key from the new site', 'vinaypn-migration' ); ?></label>
			<textarea id="vpnm-key-in" class="vpnm-input vpnm-mono" rows="3" placeholder="vpnm1.…" spellcheck="false"></textarea>
			<div class="vpnm-key-result" id="vpnm-key-result" hidden></div>
			<label class="vpnm-check"><input type="checkbox" id="vpnm-push-safety" checked> <?php esc_html_e( 'Save a backup of the new site first (recommended)', 'vinaypn-migration' ); ?></label>
		</div>

		<details class="vpnm-more">
			<summary><?php esc_html_e( 'Choose what to include', 'vinaypn-migration' ); ?></summary>
			<div class="vpnm-grid2">
				<label class="vpnm-check"><input type="checkbox" data-opt="no_media"> <?php esc_html_e( 'Leave out the media library (images, videos)', 'vinaypn-migration' ); ?></label>
				<label class="vpnm-check"><input type="checkbox" data-opt="no_plugins"> <?php esc_html_e( 'Leave out plugins', 'vinaypn-migration' ); ?></label>
				<label class="vpnm-check"><input type="checkbox" data-opt="no_themes"> <?php esc_html_e( 'Leave out themes', 'vinaypn-migration' ); ?></label>
				<label class="vpnm-check"><input type="checkbox" data-opt="no_revisions"> <?php esc_html_e( 'Leave out old post revisions', 'vinaypn-migration' ); ?></label>
				<label class="vpnm-check"><input type="checkbox" data-opt="no_spam" checked> <?php esc_html_e( 'Leave out spam and deleted comments', 'vinaypn-migration' ); ?></label>
			</div>
			<label class="vpnm-label" for="vpnm-exclude"><?php esc_html_e( 'Also leave out these folders inside wp-content (one per line)', 'vinaypn-migration' ); ?></label>
			<textarea id="vpnm-exclude" class="vpnm-input vpnm-mono" rows="2" placeholder="uploads/big-videos"></textarea>
			<p class="vpnm-hint"><?php esc_html_e( 'Caches, other backup plugins’ files and logs are always left out.', 'vinaypn-migration' ); ?></p>
		</details>

		<div class="vpnm-actions">
			<button class="vpnm-btn vpnm-btn-primary vpnm-btn-lg" data-action="move"><?php esc_html_e( 'Start moving', 'vinaypn-migration' ); ?></button>
		</div>
	</section>

	<!-- BRING (import) -->
	<section class="vpnm-view" data-view="bring">
		<h2><?php esc_html_e( 'Bring a site here', 'vinaypn-migration' ); ?></h2>
		<p class="vpnm-lead"><?php esc_html_e( 'The site you bring in replaces this one. Your address stays the same; links inside the content are updated automatically.', 'vinaypn-migration' ); ?></p>

		<div class="vpnm-tabs" role="tablist">
			<button class="is-active" data-src="key"><?php esc_html_e( 'Use a key', 'vinaypn-migration' ); ?></button>
			<button data-src="upload"><?php esc_html_e( 'Upload a file', 'vinaypn-migration' ); ?></button>
			<button data-src="link"><?php esc_html_e( 'From a link', 'vinaypn-migration' ); ?></button>
			<button data-src="server"><?php esc_html_e( 'Already on the server', 'vinaypn-migration' ); ?></button>
		</div>

		<div class="vpnm-panel is-active" data-src="key">
			<p><?php esc_html_e( 'Copy this key and paste it on the old site (VinayPN Migration → Move this site → Send straight to the new site). The old site then sends everything here.', 'vinaypn-migration' ); ?></p>
			<div class="vpnm-keybox">
				<code id="vpnm-key" class="vpnm-mono"><?php esc_html_e( 'Click “Show key”', 'vinaypn-migration' ); ?></code>
				<button class="vpnm-btn vpnm-btn-primary" data-action="show-key"><?php esc_html_e( 'Show key', 'vinaypn-migration' ); ?></button>
				<button class="vpnm-btn vpnm-btn-ghost" data-action="copy-key" hidden><?php esc_html_e( 'Copy', 'vinaypn-migration' ); ?></button>
			</div>
			<p class="vpnm-hint" id="vpnm-key-exp"></p>
			<p class="vpnm-row">
				<button class="vpnm-btn vpnm-btn-link" data-action="new-key"><?php esc_html_e( 'Make a new key', 'vinaypn-migration' ); ?></button>
				<button class="vpnm-btn vpnm-btn-link" data-action="revoke-key"><?php esc_html_e( 'Turn off receiving', 'vinaypn-migration' ); ?></button>
			</p>
			<p class="vpnm-note"><?php esc_html_e( 'Keep the key private: anyone with it can replace this site until it expires (24 hours).', 'vinaypn-migration' ); ?></p>
		</div>

		<div class="vpnm-panel" data-src="upload">
			<label class="vpnm-drop" id="vpnm-drop">
				<input type="file" id="vpnm-file" accept=".vpnm" hidden>
				<span class="vpnm-drop-icon" aria-hidden="true">&#8679;</span>
				<strong><?php esc_html_e( 'Drop your .vpnm file here, or click to choose', 'vinaypn-migration' ); ?></strong>
				<span><?php esc_html_e( 'No size limit: big files are sent in small pieces, and the upload continues where it stopped if the connection drops.', 'vinaypn-migration' ); ?></span>
			</label>
			<div class="vpnm-bar" id="vpnm-upbar" hidden><i></i><span></span></div>
		</div>

		<div class="vpnm-panel" data-src="link">
			<label class="vpnm-label" for="vpnm-url"><?php esc_html_e( 'Direct link to a .vpnm file (for example from Dropbox, Google Drive or your old host)', 'vinaypn-migration' ); ?></label>
			<div class="vpnm-row">
				<input type="url" id="vpnm-url" class="vpnm-input" placeholder="https://">
				<button class="vpnm-btn vpnm-btn-primary" data-action="fetch"><?php esc_html_e( 'Get file', 'vinaypn-migration' ); ?></button>
			</div>
		</div>

		<div class="vpnm-panel" data-src="server">
			<p><?php esc_html_e( 'For very large sites you can upload the .vpnm file with FTP or your host’s file manager into this folder, then pick it here:', 'vinaypn-migration' ); ?></p>
			<p><code class="vpnm-mono"><?php echo esc_html( $vpnm_dir ); ?></code></p>
			<div id="vpnm-server-list" class="vpnm-list"></div>
		</div>

		<div class="vpnm-preview" id="vpnm-preview" hidden></div>
	</section>

	<!-- BACKUPS -->
	<section class="vpnm-view" data-view="backups">
		<div class="vpnm-split">
			<div>
				<h2><?php esc_html_e( 'Backups', 'vinaypn-migration' ); ?></h2>
				<p class="vpnm-lead"><?php esc_html_e( 'Copies of your whole site: files and database. Download them to keep a copy off this server.', 'vinaypn-migration' ); ?></p>
			</div>
			<button class="vpnm-btn vpnm-btn-primary vpnm-btn-lg" data-action="backup-now"><?php esc_html_e( 'Back up now', 'vinaypn-migration' ); ?></button>
		</div>
		<div id="vpnm-backups" class="vpnm-list"><p class="vpnm-hint"><?php esc_html_e( 'Loading…', 'vinaypn-migration' ); ?></p></div>

		<div class="vpnm-box">
			<h3><?php esc_html_e( 'Automatic backups', 'vinaypn-migration' ); ?></h3>
			<div class="vpnm-row vpnm-wrap">
				<label class="vpnm-label-inline"><?php esc_html_e( 'How often', 'vinaypn-migration' ); ?>
					<select id="vpnm-schedule" class="vpnm-input">
						<option value="off"><?php esc_html_e( 'Off', 'vinaypn-migration' ); ?></option>
						<option value="daily"><?php esc_html_e( 'Every day', 'vinaypn-migration' ); ?></option>
						<option value="weekly"><?php esc_html_e( 'Every week', 'vinaypn-migration' ); ?></option>
					</select>
				</label>
				<label class="vpnm-label-inline"><?php esc_html_e( 'Keep the newest', 'vinaypn-migration' ); ?>
					<input type="number" id="vpnm-keep" class="vpnm-input" min="1" max="30" value="3">
				</label>
				<label class="vpnm-check"><input type="checkbox" id="vpnm-sched-media"> <?php esc_html_e( 'Skip the media library', 'vinaypn-migration' ); ?></label>
				<button class="vpnm-btn vpnm-btn-ghost" data-action="save-settings"><?php esc_html_e( 'Save', 'vinaypn-migration' ); ?></button>
			</div>
			<p class="vpnm-hint" id="vpnm-next"></p>
		</div>
	</section>

	<!-- PROGRESS -->
	<div class="vpnm-modal" id="vpnm-modal" hidden role="dialog" aria-modal="true" aria-labelledby="vpnm-m-title">
		<div class="vpnm-modal-card">
			<div class="vpnm-ring" id="vpnm-ring" style="--p:0">
				<svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52" class="bg"/><circle cx="60" cy="60" r="52" class="fg"/></svg>
				<b id="vpnm-pct">0%</b>
			</div>
			<h3 id="vpnm-m-title"><?php esc_html_e( 'Working…', 'vinaypn-migration' ); ?></h3>
			<p id="vpnm-m-msg" class="vpnm-m-msg"></p>
			<p id="vpnm-m-eta" class="vpnm-hint"></p>
			<p class="vpnm-hint" id="vpnm-m-keep"></p>
			<div id="vpnm-m-body"></div>
			<details class="vpnm-more" id="vpnm-m-logwrap" hidden><summary><?php esc_html_e( 'Details', 'vinaypn-migration' ); ?></summary><pre id="vpnm-m-log" class="vpnm-log"></pre></details>
			<div class="vpnm-actions" id="vpnm-m-actions"></div>
		</div>
	</div>
	<footer class="vpnm-foot">
		<a class="vpnm-foot-logo" href="<?php echo esc_url( VPNM_Plugin::SUPPORT_URL ); ?>" target="_blank" rel="noopener">
			<span><?php esc_html_e( 'Developed by', 'vinaypn-migration' ); ?></span>
			<img src="<?php echo esc_url( VPNM_URL . 'assets/img/vinaypn-logo.svg' ); ?>" width="120" height="40" alt="<?php esc_attr_e( 'Vinay PN – WordPress Sites & SEO Expert', 'vinaypn-migration' ); ?>">
		</a>
		<span class="vpnm-foot-help"><?php esc_html_e( 'Need help with a move?', 'vinaypn-migration' ); ?> <a href="<?php echo esc_url( VPNM_Plugin::SUPPORT_URL ); ?>" target="_blank" rel="noopener">vinaypn.org</a></span>
	</footer>
	<div class="vpnm-toast" id="vpnm-toast" role="status" aria-live="polite" hidden></div>
</div>
