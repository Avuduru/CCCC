export const config = {
    /**
     * The URL of the proxy server. 
     * Since the proxy is on the same server, we use a relative path.
     */
    WORKER_URL: 'proxy.php',

    // Links from the tool to the new platform pages (library, work pages): the library link in the
    // top bar / phone links and the "saved" note after a rating. Off until the owner has checked them;
    // the pages themselves still answer at their addresses (noindex). Set true to show them.
    PLATFORM_LINKS: false,

    // Design settings (Use cqw/cqh for canvas elements)
    DESIGN: {
        horizontal: {
            titleSize: '10cqw',
            genreSize: '5cqw',
            synopsisSize: '4cqw'
        },
        vertical: {
            titleSize: '10cqw'
        }
    }
};

