/* global kmbtlAjax */
jQuery( document ).ready( function ( $ ) {

	/* ------------------------------------------------------------------ */
	/* Add rule                                                             */
	/* ------------------------------------------------------------------ */
	$( '#kmbtl-add-rule' ).on( 'click', function () {
		var keyword = $( '#kmbtl-keyword' ).val().trim();
		var url     = $( '#kmbtl-target' ).val();

		if ( ! keyword || ! url ) {
			alert( kmbtlAjax.error_fields );
			return;
		}

		var $btn = $( this );
		$btn.prop( 'disabled', true );

		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_add_rule', nonce: kmbtlAjax.nonce, keyword: keyword, url: url },
			success: function ( response ) {
				if ( response.success ) {
					location.reload();
				} else {
					alert( 'Error: ' + response.data );
					$btn.prop( 'disabled', false );
				}
			},
			error: function () {
				alert( 'Server error. Please try again.' );
				$btn.prop( 'disabled', false );
			}
		} );
	} );

	/* ------------------------------------------------------------------ */
	/* Delete rule                                                          */
	/* ------------------------------------------------------------------ */
	$( document ).on( 'click', '.kmbtl-delete-rule', function () {
		if ( ! confirm( kmbtlAjax.confirm_delete ) ) {
			return;
		}

		var ruleId = $( this ).data( 'id' );
		var $item  = $( this ).closest( '.kmbtl-rule-item' );

		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_delete_rule', nonce: kmbtlAjax.nonce, rule_id: ruleId },
			success: function ( response ) {
				if ( response.success ) {
					$item.fadeOut( 250, function () { $( this ).remove(); } );
				} else {
					alert( 'Error: ' + response.data );
				}
			},
			error: function () {
				alert( 'Server error. Please try again.' );
			}
		} );
	} );

	/* ------------------------------------------------------------------ */
	/* Smart suggestions                                                    */
	/* ------------------------------------------------------------------ */
	$( '#kmbtl-get-suggestions' ).on( 'click', function () {
		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( 'Loading...' );

		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_get_suggestions', nonce: kmbtlAjax.nonce },
			success: function ( response ) {
				if ( response.success && response.data.length > 0 ) {
					var html = '<div class="kmbtl-suggestions-list">';
					$.each( response.data, function ( i, s ) {
						html += '<div class="kmbtl-suggestion-item">';
						html += '<strong>' + $( '<span>' ).text( s.keyword ).html() + '</strong> &rarr; ';
						html += '<a href="' + $( '<span>' ).text( s.url ).html() + '" target="_blank" rel="noopener">'
							  + $( '<span>' ).text( s.title ).html() + '</a>';
						html += '<button class="button button-small kmbtl-add-suggested"'
							  + ' data-keyword="' + $( '<span>' ).text( s.keyword ).html() + '"'
							  + ' data-url="'     + $( '<span>' ).text( s.url     ).html() + '">'
							  + 'Add</button>';
						html += '</div>';
					} );
					html += '</div>';
					$( '#kmbtl-suggestions-list' ).html( html );
					$( '.kmbtl-suggestions' ).slideDown();
				} else {
					alert( 'No suggestions found.' );
				}
			},
			complete: function () {
				$btn.prop( 'disabled', false ).text( 'Get Smart Suggestions' );
			}
		} );
	} );

	/* Add a suggested rule */
	$( document ).on( 'click', '.kmbtl-add-suggested', function () {
		var keyword = $( this ).data( 'keyword' );
		var url     = $( this ).data( 'url' );
		var $btn    = $( this );
		$btn.prop( 'disabled', true );

		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_add_rule', nonce: kmbtlAjax.nonce, keyword: keyword, url: url },
			success: function ( response ) {
				if ( response.success ) {
					location.reload();
				} else {
					alert( 'Error: ' + response.data );
					$btn.prop( 'disabled', false );
				}
			}
		} );
	} );

	/* ------------------------------------------------------------------ */
	/* View posts modal                                                     */
	/* ------------------------------------------------------------------ */
	$( document ).on( 'click', '.kmbtl-view-posts', function () {
		var keyword = $( this ).data( 'keyword' );
		$( '#kmbtl-modal-title' ).text( 'Posts linked with: "' + keyword + '"' );
		$( '#kmbtl-modal-body' ).html( '<div class="kmbtl-modal-loading">Loading...</div>' );
		$( '#kmbtl-modal-overlay' ).fadeIn( 200 );

		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_get_rule_posts', nonce: kmbtlAjax.nonce, keyword: keyword },
			success: function ( response ) {
				if ( response.success && response.data.length > 0 ) {
					var html = '<div class="kmbtl-modal-post-list">';
					$.each( response.data, function ( i, p ) {
						var badge = p.type === 'page' ? 'Page' : 'Post';
						html += '<div class="kmbtl-modal-post-item">';
						html += '<span class="kmbtl-post-type-badge">' + badge + '</span>';
						html += '<span class="kmbtl-post-title">' + $( '<span>' ).text( p.title ).html() + '</span>';
						html += '<div class="kmbtl-post-actions">';
						html += '<a href="' + $( '<span>' ).text( p.edit_url ).html() + '" class="button button-small" target="_blank" rel="noopener">Edit</a>';
						html += '<a href="' + $( '<span>' ).text( p.url ).html()      + '" class="button button-small" target="_blank" rel="noopener">View</a>';
						html += '</div></div>';
					} );
					html += '</div>';
					html += '<p style="margin-top:12px;color:#666;font-size:12px;">Total: ' + response.data.length + ' post(s)</p>';
					$( '#kmbtl-modal-body' ).html( html );
				} else if ( response.success ) {
					$( '#kmbtl-modal-body' ).html( '<div class="kmbtl-modal-empty">No posts found with this link.</div>' );
				} else {
					$( '#kmbtl-modal-body' ).html( '<div class="kmbtl-modal-empty">Error: ' + response.data + '</div>' );
				}
			},
			error: function () {
				$( '#kmbtl-modal-body' ).html( '<div class="kmbtl-modal-empty">Server communication error.</div>' );
			}
		} );
	} );

	/* Close modal */
	$( '#kmbtl-modal-close' ).on( 'click', function () {
		$( '#kmbtl-modal-overlay' ).fadeOut( 200 );
	} );

	$( '#kmbtl-modal-overlay' ).on( 'click', function ( e ) {
		if ( e.target === this ) {
			$( '#kmbtl-modal-overlay' ).fadeOut( 200 );
		}
	} );

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			$( '#kmbtl-modal-overlay' ).fadeOut( 200 );
		}
	} );

	/* ------------------------------------------------------------------ */
	/* Re-link All with progress bar                                        */
	/* ------------------------------------------------------------------ */
	$( '#kmbtl-relink-all' ).on( 'click', function () {
		if ( ! confirm( kmbtlAjax.confirm_relink ) ) {
			return;
		}

		var $btn    = $( this );
		var $wrap   = $( '#kmbtl-progress-wrap' );
		var $bar    = $( '#kmbtl-progress-bar' );
		var $text   = $( '#kmbtl-progress-text' );
		var $pct    = $( '#kmbtl-progress-percent' );
		var $log    = $( '#kmbtl-progress-log' );
		var $result = $( '#kmbtl-relink-result' );

		$btn.prop( 'disabled', true ).text( 'Processing...' );
		$wrap.slideDown();
		$log.html( '' );
		$result.hide();
		$bar.css( 'width', '0%' );
		$text.text( 'Counting posts...' );
		$pct.text( '0%' );

		var totalPosts  = 0;
		var processed   = 0;
		var totalLinked = 0;

		/* Step 1: get total count */
		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_count_posts', nonce: kmbtlAjax.nonce },
			success: function ( response ) {
				if ( ! response.success ) {
					finish( 'Error counting posts.' );
					return;
				}
				totalPosts = response.data.total;
				$text.text( 'Processing 0 of ' + totalPosts + ' posts...' );
				processBatch( 0 );
			},
			error: function () {
				finish( 'Server error while counting posts.' );
			}
		} );

		function processBatch( offset ) {
			$.ajax( {
				url:  kmbtlAjax.ajaxurl,
				type: 'POST',
				data: { action: 'kmbtl_relink_batch', nonce: kmbtlAjax.nonce, offset: offset },
				success: function ( response ) {
					if ( ! response.success ) {
						finish( 'Error: ' + response.data );
						return;
					}

					var data = response.data;
					processed   += data.batch_count;
					totalLinked += data.linked_count;

					var pct = totalPosts > 0 ? Math.round( ( processed / totalPosts ) * 100 ) : 100;
					$bar.css( 'width', pct + '%' );
					$pct.text( pct + '%' );
					$text.text( 'Processing ' + processed + ' of ' + totalPosts + ' posts...' );

					$.each( data.processed, function ( i, p ) {
						if ( p.linked ) {
							$log.prepend( '<div class="kmbtl-log-linked">&#10003; [' + p.type + '] ' + $( '<span>' ).text( p.title ).html() + ' &mdash; link added</div>' );
						} else {
							$log.prepend( '<div class="kmbtl-log-skip">&mdash; [' + p.type + '] ' + $( '<span>' ).text( p.title ).html() + ' &mdash; no changes</div>' );
						}
					} );

					if ( data.done ) {
						finish( null, totalLinked );
					} else {
						processBatch( offset + data.batch_count );
					}
				},
				error: function () {
					finish( 'Network error at batch offset ' + offset );
				}
			} );
		}

		function finish( error, linked ) {
			$btn.prop( 'disabled', false ).text( 'Re-link All Posts' );
			$bar.css( 'width', '100%' );
			$pct.text( '100%' );

			if ( error ) {
				$text.text( 'Error!' );
				$result.removeClass( 'kmbtl-result-success' )
					.addClass( 'kmbtl-result-error' )
					.text( error )
					.show();
			} else {
				$text.text( 'Done!' );
				$result.removeClass( 'kmbtl-result-error' )
					.addClass( 'kmbtl-result-success' )
					.html( 'Done! ' + linked + ' post(s) have been updated. <a href="" onclick="location.reload();return false;">Reload page</a> to see updated stats.' )
					.show();
			}
		}
	} );

	/* ------------------------------------------------------------------ */
	/* Remove all smart links                                               */
	/* ------------------------------------------------------------------ */
	$( '#kmbtl-remove-all-links' ).on( 'click', function () {
		if ( ! confirm( kmbtlAjax.confirm_remove ) ) {
			return;
		}

		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( 'Processing...' );

		$.ajax( {
			url:  kmbtlAjax.ajaxurl,
			type: 'POST',
			data: { action: 'kmbtl_remove_all_links', nonce: kmbtlAjax.nonce },
			success: function ( response ) {
				if ( response.success ) {
					alert( 'Links removed from ' + response.data.removed + ' post(s).' );
					location.reload();
				} else {
					alert( 'Error: ' + response.data );
				}
			},
			error: function () {
				alert( 'Server error. Please try again.' );
			},
			complete: function () {
				$btn.prop( 'disabled', false ).text( 'Remove All Smart Links' );
			}
		} );
	} );

} );
