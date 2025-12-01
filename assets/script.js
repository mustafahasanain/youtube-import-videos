/**
 * MikroTik YouTube Videos - JavaScript
 * Handles Load More functionality
 */

(function($) {
    'use strict';

    $(document).ready(function() {

        /**
         * Load More Button Handler
         */
        $('.mikrotik-load-more-btn').on('click', function(e) {
            e.preventDefault();

            var $button = $(this);
            var $container = $button.closest('.mikrotik-youtube-container');
            var $hiddenVideos = $container.find('.mikrotik-video-item.mikrotik-video-hidden');
            var initialLoad = parseInt($button.data('initial')) || 3;

            // Prevent multiple clicks
            if ($button.hasClass('loading')) {
                return;
            }

            // Add loading state
            $button.addClass('loading');
            var originalText = $button.text();
            $button.text('Loading...');

            // Show next batch of videos with animation
            var videosToShow = $hiddenVideos.slice(0, initialLoad);

            setTimeout(function() {
                videosToShow.each(function(index) {
                    var $video = $(this);
                    setTimeout(function() {
                        $video.removeClass('mikrotik-video-hidden')
                              .addClass('mikrotik-video-show');
                    }, index * 100); // Stagger animation
                });

                // Check if there are more videos to load
                setTimeout(function() {
                    var remainingHidden = $container.find('.mikrotik-video-item.mikrotik-video-hidden').length;

                    if (remainingHidden === 0) {
                        // No more videos - hide the button
                        $button.fadeOut(300);
                    } else {
                        // More videos available - reset button
                        $button.removeClass('loading');
                        $button.text(originalText);
                    }
                }, videosToShow.length * 100 + 300);

            }, 300); // Small delay for better UX
        });

        /**
         * Lazy load YouTube thumbnails
         * Improves page load performance
         */
        if ('IntersectionObserver' in window) {
            var imageObserver = new IntersectionObserver(function(entries, observer) {
                entries.forEach(function(entry) {
                    if (entry.isIntersecting) {
                        var img = entry.target;
                        if (img.dataset.src) {
                            img.src = img.dataset.src;
                            img.removeAttribute('data-src');
                            imageObserver.unobserve(img);
                        }
                    }
                });
            });

            $('.mikrotik-video-thumbnail img').each(function() {
                imageObserver.observe(this);
            });
        }

        /**
         * Video thumbnail click tracking (optional)
         * You can add analytics here if needed
         */
        $('.mikrotik-video-item a').on('click', function() {
            var videoUrl = $(this).attr('href');

            // Optional: Send analytics event
            if (typeof gtag !== 'undefined') {
                gtag('event', 'video_click', {
                    'event_category': 'MikroTik YouTube Feed',
                    'event_label': videoUrl
                });
            }
        });

        /**
         * Smooth scroll animation for dynamically loaded videos
         */
        function smoothScrollToElement($element, offset) {
            offset = offset || 100;

            $('html, body').animate({
                scrollTop: $element.offset().top - offset
            }, 600);
        }

    });

})(jQuery);
