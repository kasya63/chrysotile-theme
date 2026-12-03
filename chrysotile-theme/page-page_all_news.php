<?php
/**
 * Template Name: Все новости
 * Template Post Type: page
 *
 * Template for the hidden "all news" page (/page_all_news/).
 * Full-width grid/list of all published posts, no sidebar.
 *
 * @package Chrysotile_Child
 */

get_header();

$view     = ( isset( $_GET['view'] ) && 'list' === $_GET['view'] ) ? 'list' : 'grid';
$grid_url = esc_url( add_query_arg( 'view', 'grid' ) );
$list_url = esc_url( add_query_arg( 'view', 'list' ) );

$paged = max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );

$all_posts = new WP_Query(
	array(
		'post_type'           => 'post',
		'post_status'         => 'publish',
		'posts_per_page'      => 24,
		'paged'               => $paged,
		'orderby'             => 'date',
		'order'               => 'DESC',
		'ignore_sticky_posts' => true,
	)
);
?>

<section class="chrysotile-section">
	<div class="chrysotile-section-header chrysotile-category-header">
		<div class="chrysotile-category-header-main">
			<h2><?php esc_html_e( 'Все новости', 'chrysotile-child' ); ?></h2>
			<div class="chrysotile-cat-view-toggle" aria-label="<?php esc_attr_e( 'Режим отображения', 'chrysotile-child' ); ?>">
				<a href="<?php echo $grid_url; ?>" class="chrysotile-cat-view-btn <?php echo ( 'list' !== $view ) ? 'is-active' : ''; ?>">
					<?php esc_html_e( 'Плитка', 'chrysotile-child' ); ?>
				</a>
				<a href="<?php echo $list_url; ?>" class="chrysotile-cat-view-btn <?php echo ( 'list' === $view ) ? 'is-active' : ''; ?>">
					<?php esc_html_e( 'Список', 'chrysotile-child' ); ?>
				</a>
			</div>
		</div>
	</div>
</section>

<section class="chrysotile-all-news-layout">
	<?php if ( $all_posts->have_posts() ) : ?>
		<?php if ( 'list' === $view ) : ?>
			<div class="chrysotile-cat-list-view" aria-label="<?php esc_attr_e( 'Все новости списком', 'chrysotile-child' ); ?>">
				<?php
				while ( $all_posts->have_posts() ) :
					$all_posts->the_post();
					?>
					<article class="chrysotile-cat-list-item<?php if ( ! has_post_thumbnail() ) echo ' no-thumb'; ?>">
						<?php if ( has_post_thumbnail() ) : ?>
							<a class="chrysotile-cat-list-thumb" href="<?php the_permalink(); ?>">
								<?php the_post_thumbnail( 'medium_large' ); ?>
								<span class="chrysotile-cat-date-badge"><?php echo esc_html( get_the_date() ); ?></span>
							</a>
						<?php endif; ?>
						<div class="chrysotile-cat-list-body">
							<a href="<?php the_permalink(); ?>">
								<?php if ( ! has_post_thumbnail() ) : ?>
									<span class="chrysotile-no-thumb-date"><?php echo esc_html( get_the_date() ); ?></span>
								<?php endif; ?>
								<h2><?php the_title(); ?></h2>
							</a>
						</div>
					</article>
				<?php endwhile; ?>
			</div>
		<?php else : ?>
			<div class="chrysotile-cat-grid chrysotile-all-news-grid" aria-label="<?php esc_attr_e( 'Все новости плиткой', 'chrysotile-child' ); ?>">
				<?php
				while ( $all_posts->have_posts() ) :
					$all_posts->the_post();
					?>
					<article class="chrysotile-cat-grid-card<?php if ( ! has_post_thumbnail() ) echo ' no-thumb'; ?>">
						<?php if ( has_post_thumbnail() ) : ?>
							<a class="chrysotile-cat-grid-thumb" href="<?php the_permalink(); ?>">
								<?php the_post_thumbnail( 'medium_large' ); ?>
								<span class="chrysotile-cat-date-badge"><?php echo esc_html( get_the_date() ); ?></span>
							</a>
						<?php endif; ?>
						<a class="chrysotile-cat-grid-title" href="<?php the_permalink(); ?>">
							<?php if ( ! has_post_thumbnail() ) : ?>
								<span class="chrysotile-no-thumb-date"><?php echo esc_html( get_the_date() ); ?></span>
							<?php endif; ?>
							<h2><?php the_title(); ?></h2>
						</a>
					</article>
				<?php endwhile; ?>
			</div>
		<?php endif; ?>

		<?php
		$big = 999999999;
		echo paginate_links(
			array(
				'base'      => str_replace( $big, '%#%', esc_url( get_pagenum_link( $big ) ) ),
				'format'    => '?paged=%#%',
				'current'   => $paged,
				'total'     => $all_posts->max_num_pages,
				'prev_text' => __( 'Назад', 'chrysotile-child' ),
				'next_text' => __( 'Далее', 'chrysotile-child' ),
				'type'      => 'plain',
			)
		);
		?>
	<?php else : ?>
		<p><?php esc_html_e( 'Новостей пока нет.', 'chrysotile-child' ); ?></p>
	<?php endif; ?>
	<?php wp_reset_postdata(); ?>
</section>

<?php get_footer(); ?>
