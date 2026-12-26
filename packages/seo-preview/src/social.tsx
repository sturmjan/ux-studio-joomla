import type { LabelKey } from './labels';
import { CroppedImage, Frame, Lines, usePreview } from './shared';
import { SPECS } from './specs';
import { hostname } from './url';
import type { CardText, NetworkId, PreviewData, PreviewProps } from './types';

export function cardText( data: PreviewData, network: NetworkId ): Required<Pick<CardText, 'title' | 'description'>> & Pick<CardText, 'image'> {
	const x: CardText = network.startsWith( 'x-' ) ? data.x ?? {} : {};
	return {
		title: x.title || data.social?.title || data.title,
		description: x.description || data.social?.description || data.description,
		image: x.image ?? data.social?.image ?? data.image,
	};
}

type Layout = 'stacked' | 'side' | 'overlay' | 'quote';

function Card( props: PreviewProps & { id: NetworkId; name: LabelKey; layout: Layout; domainFirst?: boolean } ) {
	const { labels, measure, theme } = usePreview( props );
	const { data, id, layout } = props;
	const spec = SPECS[ id ];
	const text = cardText( data, id );
	const domain = <span className="uxsp-domain">{ hostname( data.url ) }</span>;
	const site = <span className="uxsp-sitename">{ data.siteName || hostname( data.url ) }</span>;
	const image = <CroppedImage image={ text.image } ratio={ spec.image?.ratio ?? 1.91 } labels={ labels } />;
	return (
		<Frame id={ id } name={ labels[ props.name ] } labels={ labels } theme={ theme }>
			<div className={ `uxsp-card uxsp-card-${ layout }` }>
				{ ( layout === 'stacked' || layout === 'overlay' || layout === 'side' ) && image }
				<div className="uxsp-card-text">
					{ layout === 'quote' && site }
					{ props.domainFirst && domain }
					<Lines text={ text.title } spec={ spec.title } measure={ measure } className="uxsp-title" empty={ labels.no_title } />
					{ spec.description && (
						<Lines text={ text.description } spec={ spec.description } measure={ measure } className="uxsp-description" empty={ labels.no_description } />
					) }
					{ ! props.domainFirst && layout !== 'quote' && domain }
				</div>
				{ layout === 'quote' && image }
			</div>
		</Frame>
	);
}

export const FacebookPreview = ( props: PreviewProps ) => <Card { ...props } id="facebook" name="facebook" layout="stacked" domainFirst />;
export const MessengerPreview = ( props: PreviewProps ) => <Card { ...props } id="messenger" name="messenger" layout="stacked" />;
export const LinkedInPreview = ( props: PreviewProps ) => <Card { ...props } id="linkedin" name="linkedin" layout="stacked" />;
export const WhatsAppPreview = ( props: PreviewProps ) => <Card { ...props } id="whatsapp" name="whatsapp" layout="side" />;
export const SlackPreview = ( props: PreviewProps ) => <Card { ...props } id="slack" name="slack" layout="quote" />;
export const DiscordPreview = ( props: PreviewProps ) => <Card { ...props } id="discord" name="discord" layout="quote" />;

export function XPreview( { card, ...props }: PreviewProps & { card?: 'summary' | 'summary_large_image' } ) {
	return ( card ?? props.data.x?.card ?? 'summary_large_image' ) === 'summary'
		? <Card { ...props } id="x-small" name="x_small" layout="side" domainFirst />
		: <Card { ...props } id="x-large" name="x_large" layout="overlay" />;
}
