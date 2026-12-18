<?php

// UDP Social — "What's this?" point-and-ask help (Cat2 — new file)
//
// Started from the help box or /help. The next thing the person taps opens a small dialog saying
// what it is and when to use it, instead of doing its normal job. Things that open a menu do open,
// with a note beside the menu, and the tool stays on so an item inside can be asked about.
//
// This file holds all the words and the map from each explanation to the elements it covers.
// The runtime is view/theme/udp/templates/udp/whats_this.tpl. Plan: ~/udp/Whats-This-Plan.md
//
// Selectors: frio draws the post controls twice (computer and phone) with the same ids, and once per
// post, so match by class or id prefix, never by one full id. Text is shown as plain text, not HTML.

namespace Friendica\Util;

class UdpWhatsThis
{
	/**
	 * Explanations by key: title, text, sel (CSS selectors),
	 * optional trail = a UdpWelcome::trails() key, with trail_label for its button. The trail key also
	 * finds the "Read more" article (a WordPress item with the same "Show-me trail").
	 */
	public static function items(): array
	{
		return [
			// ── Getting around ───────────────────────────────────────────────
			'feed' => [
				'title' => 'Your timeline',
				'text'  => 'Posts from the people and sites you follow, with the newest conversations on top. Nothing is ranked or promoted.',
				'sel'   => ['[data-udp-spot="timeline"]'],
			],
			'me' => [
				'title' => 'Your page',
				'text'  => 'Your own page, with your posts and profile. It\'s what people see when they tap your name.',
				'sel'   => ['#topbar-first a[accesskey="p"]', '[data-udp-spot="profile"]'],
			],
			'alerts' => [
				'title' => 'Alerts',
				'text'  => 'Things waiting for you: mentions, comments on your posts, and people asking to connect.',
				'sel'   => ['a[data-udp-spot="alerts"]', '#nav-user-menu a[href^="notifications"]'],
			],
			'messages' => [
				'title' => 'Messages',
				'text'  => 'Private conversations with the people you choose. Use this instead of a post when it\'s just between you.',
				'sel'   => ['#nav-messages-link', 'a.nav-commlink[href="message"]', '#udp-bottom-nav a[href="message"]',
					'#udp-user-menu a[href="message"]', 'a[href$="message/new"]'],
			],
			'contacts' => [
				'title'       => 'Contacts',
				'text'        => 'Everyone you\'re connected with. Come here to follow someone new, or to sort people into circles.',
				'sel'         => ['#nav-contacts-link', '#nav-menu-contacts-link', '[data-udp-spot="m-contacts"]'],
				'trail'       => 'connecting',
				'trail_label' => 'Show me how to follow someone',
			],
			'groups' => [
				'title'       => 'Groups',
				'text'        => 'Shared spaces, like a family chat or a book club. Every member can post, and every member sees every post.',
				'sel'         => ['[data-udp-spot="groups"]', '[data-udp-spot="m-groups"]'],
				'trail'       => 'groups',
				'trail_label' => 'Show me how to start one',
			],
			'calendar' => [
				'title' => 'Calendar',
				'text'  => 'Events you\'ve made or been invited to. Add a birthday, a game or a potluck here.',
				'sel'   => ['#nav-calendar-link', '#udp-user-menu a[href="calendar"]'],
			],
			'search' => [
				'title' => 'Search',
				'text'  => 'Find people, posts and #tags. To connect with someone, you can paste their full address here.',
				'sel'   => ['#search-box', '#udp-search-toggle', '#udp-search-bar'],
			],

			// ── Writing a post ───────────────────────────────────────────────
			'new-post' => [
				'title'       => 'New post',
				'text'        => 'Start a post here. You\'ll pick who sees it before it goes out.',
				'sel'         => ['#udp-jot-main', '#udp-jot-timeline', '[data-udp-spot="compose-option"]'],
				'trail'       => 'posting',
				'trail_label' => 'Show me how to post',
			],
			'neighborhood' => [
				'title' => 'Your neighborhood',
				'text'  => 'Everyone in this community and the communities it\'s paired with can see the post. Good for news you\'d tell any neighbor.',
				'sel'   => ['[id^="visibility-public-heading-"]', '[id^="visibility-public-panel-"]'],
			],
			'limited' => [
				'title' => 'Limited/Private',
				'text'  => 'Only the people or circles you list can see the post. Good for family photos, or plans for a few friends.',
				'sel'   => ['[id^="visibility-custom-heading-"]', '[id^="visibility-custom-panel-"]'],
			],
			'camera' => [
				'title' => 'Add photos or files',
				'text'  => 'Add photos, videos or files from your device.',
				'sel'   => ['[data-udp-spot="camera"]'],
			],
			'media-library' => [
				'title' => 'Media library',
				'text'  => 'Reuse a photo or video you\'ve already uploaded, without uploading it again.',
				'sel'   => ['[id^="udp-media-drawer-btn-"]'],
			],
			'content-warning' => [
				'title' => 'Content warning',
				'text'  => 'Puts a short note in front of your post, so people choose whether to open it. Kind for spoilers or hard news.',
				'sel'   => ['[onclick*="\'abstract\'"]'],
			],
			'keep-original' => [
				'title' => 'Keep full-resolution original',
				'text'  => 'Keeps the full-size photo as well as the smaller copy we normally show. Turn it on for pictures someone may want to print.',
				'sel'   => ['.udp-keep-original-row'],
			],

			// ── On a post ────────────────────────────────────────────────────
			'audience' => [
				'title' => 'Who can see this',
				'text'  => 'Shows who this post was shared with. A lock means chosen people only. A globe means it was shared more widely. Tap it any time for details.',
				'sel'   => ['.wall-item-container .navicon.lock'],
			],
			'comment' => [
				'title' => 'Comment',
				'text'  => 'Reply to this post. Your reply joins the conversation, so others in it may see it too.',
				'sel'   => ['.button-comments'],
			],
			'like' => [
				'title' => 'Like or dislike',
				'text'  => 'A quick way to react. People who can see the post can see that it was you. Tap again to take it back.',
				'sel'   => ['.button-likes'],
			],
			'reshare' => [
				'title' => 'Reshare',
				'text'  => 'Passes this post along to the people who follow you, as it is. You won\'t see this on private posts.',
				'sel'   => ['[id^="announce-"]'],
			],
			'quote' => [
				'title' => 'Quote share',
				'text'  => 'Starts a new post of your own with this one inside it, so you can add your thoughts.',
				'sel'   => ['[id^="share-"]'],
			],
			'star' => [
				'title' => 'Star',
				'text'  => 'Saves a post so you can find it again under Starred. Only you see your stars.',
				'sel'   => ['[id^="star-"]', '[id^="unstar-"]'],
			],
			'pin' => [
				'title' => 'Pin',
				'text'  => 'Keeps one of your posts at the top of your page. Good for an introduction. Private posts can\'t be pinned.',
				'sel'   => ['[id^="pin-"]', '[id^="unpin-"]'],
			],
			'delete' => [
				'title' => 'Delete or remove',
				'text'  => '"Delete globally" removes the post here and asks other communities that received it to remove it too. "Remove locally" only clears it from your view.',
				'sel'   => ['.wall-item-container .navicon.delete'],
			],
			'less-of' => [
				'title' => 'Block, ignore or collapse',
				'text'  => 'Three sizes of "less of this person". Collapse folds up their posts. Ignore hides them from you. Block also ends the connection between you.',
				'sel'   => ['.wall-item-container .navicon.block', '.wall-item-container .navicon.collapse',
					'a.navicon.ignore[href^="javascript:ignoreAuthor"]'],
			],
			'report' => [
				'title' => 'Report post',
				'text'  => 'Tells the person who runs this community that something is wrong. Use it for spam, safety worries or broken rules.',
				'sel'   => ['a.navicon.ignore[href*="moderation/report"]'],
			],
		];
	}

	/**
	 * Things that open a menu or panel. They open normally, and a note appears beside the menu:
	 * "This opened {name}." + text. panel = selector of what opens ('' = the dropdown next to the button).
	 */
	public static function openers(): array
	{
		return [
			['name' => 'the post menu', 'text' => 'More things you can do with this post.', 'panel' => '',
				'sel' => ['[id^="dropdownMenuOptions-"]']],
			['name' => 'the share menu', 'text' => 'Ways to pass this post along.', 'panel' => '',
				'sel' => ['[id^="shareMenuOptions-"]']],
			['name' => 'your alerts', 'text' => 'Things waiting for you: mentions, comments on your posts, and people asking to connect.',
				'panel' => '#nav-notifications-menu', 'sel' => ['#nav-notifications-menu-btn']],
			['name' => 'your menu', 'text' => 'Your profile, settings and the rest of this site.',
				'panel' => '#nav-user-menu', 'sel' => ['#main-menu']],
			['name' => 'your menu', 'text' => 'Your profile, settings and the rest of this site.',
				'panel' => '#udp-user-menu .udp-user-menu-panel', 'sel' => ['#udp-menu-toggle']],
			['name' => 'the post choices', 'text' => 'Write a post, or message one person.', 'panel' => '',
				'sel' => ['#jotOpen .dropdown-toggle']],
			['name' => 'the post choices', 'text' => 'Write a post, or message one person.',
				'panel' => '#udp-compose-sheet .udp-compose-sheet-panel', 'sel' => ['#udp-compose-btn']],
			['name' => 'the side panel', 'text' => 'Extra tools for the page you\'re on.', 'panel' => 'aside',
				'sel' => ['#udp-sidebar-toggle']],
			['name' => 'the post options', 'text' => 'Pick who sees your post, and more.',
				'panel' => '#permissions-section', 'sel' => ['#toggle-permissions']],
		];
	}

	/** Nearest-thing fallbacks, used only when nothing above matches. Not outlined. */
	public static function areas(): array
	{
		return [
			['title' => 'The help button', 'text' => 'Guides, the tour and this tool. It\'s on every page.', 'sel' => ['#udp-help']],
			['title' => 'A comment', 'text' => 'Someone\'s reply in this conversation. Tap the icons below it to respond.',
				'sel' => ['.wall-item-container.comment']],
			['title' => 'A post', 'text' => 'Something a person or site shared. Tap the icons below it to respond, or the three dots for more.',
				'sel' => ['.wall-item-container']],
		];
	}

	/**
	 * Everything the runtime needs, as JSON that is safe inside a <script> block.
	 */
	public static function runtimeJson(bool $isAdmin): string
	{
		$trails = UdpWelcome::trails($isAdmin);
		$items  = [];
		foreach (self::items() as $key => $item) {
			$trail   = $item['trail'] ?? '';
			$items[] = [
				'key'   => $key,
				'title' => $item['title'],
				'text'  => $item['text'],
				'sel'   => $item['sel'],
				'path'  => $trails[$trail] ?? null,
				'label' => $item['trail_label'] ?? 'Show me where',
				'blog'  => $trail === '' ? '' : UdpWelcome::stepBlogUrl(['show' => [$trail]], $isAdmin),
			];
		}

		return json_encode(
			['items' => $items, 'openers' => self::openers(), 'areas' => self::areas()],
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
	}
}
