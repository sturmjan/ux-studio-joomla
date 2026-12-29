export type ObjectType = 'post' | 'page' | 'product' | 'term' | 'user';
export type Language = 'cs' | 'sk' | 'en';
export type Status = 'good' | 'ok' | 'bad' | 'na';
export type Grade = 'good' | 'ok' | 'bad';
export type GroupId = 'basic' | 'additional' | 'title' | 'readability' | 'product';

export type Params = Record<string, string | number>;

export interface AnalyzerInput {
	type: ObjectType;
	/** Resolved SEO title (variables already replaced). */
	title: string;
	/** Resolved meta description. */
	description: string;
	/** Full URL, path or slug. */
	url: string;
	/** Rendered or raw HTML of the content. */
	content: string;
	/** First keyword is the primary one. */
	keywords: string[];
	/** 'cs', 'sk', 'en' or a locale such as 'cs_CZ'. Default 'en'. */
	locale?: string;
	/** Home URL of the site, used to tell internal links from external ones. */
	siteUrl?: string;
	/** Images that are not part of the HTML (featured image, product gallery). */
	images?: { src?: string; alt?: string }[];
	/** True when the primary keyword is used by another object. Leave out when unknown. */
	keywordUsedElsewhere?: boolean;
	/** True when a table of contents is added outside of the HTML. */
	hasToc?: boolean;
	product?: { hasSchema?: boolean; reviewsEnabled?: boolean };
}

export interface AnalyzeOptions {
	/** Test ids to leave out. */
	disabled?: TestId[];
	/** Minimum word counts per object type for 'good' and 'ok'. */
	contentLength?: Partial<Record<ObjectType, { good: number; ok: number }>>;
}

export type TestId =
	| 'keyword_in_title'
	| 'keyword_in_description'
	| 'keyword_in_url'
	| 'keyword_in_first_content'
	| 'keyword_in_content'
	| 'content_length'
	| 'keyword_in_subheadings'
	| 'keyword_in_image_alt'
	| 'keyword_density'
	| 'secondary_keywords'
	| 'keyword_unique'
	| 'url_length'
	| 'internal_links'
	| 'external_links'
	| 'external_dofollow'
	| 'title_keyword_start'
	| 'title_sentiment'
	| 'title_power_word'
	| 'title_number'
	| 'toc'
	| 'short_paragraphs'
	| 'media'
	| 'product_schema'
	| 'reviews_enabled';

export interface TestResult {
	id: TestId;
	group: GroupId;
	status: Status;
	points: number;
	/** 0 when the status is 'na'. */
	max: number;
	/** Key into `messages`. */
	message: string;
	params: Params;
}

export interface GroupResult {
	id: GroupId;
	status: Status;
	points: number;
	max: number;
	tests: TestId[];
}

export interface KeywordReport {
	keyword: string;
	primary: boolean;
	inTitle: boolean;
	inDescription: boolean;
	inUrl: boolean;
	count: number;
	density: number;
}

export interface AnalysisResult {
	score: number;
	grade: Grade;
	words: number;
	groups: GroupResult[];
	tests: TestResult[];
	keywords: KeywordReport[];
}

export interface SuggestInput {
	type?: ObjectType;
	locale?: string;
	/** Primary keyword. */
	keyword?: string;
	/** Current title of the object. */
	title: string;
	/** HTML content; descriptions are built only from its sentences. */
	content?: string;
	excerpt?: string;
	siteName?: string;
	/** Default '|'. */
	separator?: string;
	/** Place the page is about. Used only when given. */
	location?: string;
	/** Current year. Used only when given. */
	year?: number;
	/** Number of tips or items the content really has. Used only when given. */
	itemCount?: number;
}

export interface Suggestion {
	text: string;
	/** Key into `messages`. */
	reason: string;
	/** Estimated width in pixels at the size used by search results. */
	width: number;
	/** 0-100 */
	score: number;
}
