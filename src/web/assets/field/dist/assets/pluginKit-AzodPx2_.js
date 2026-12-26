import{i as e,n as t,t as n}from"./tablemakerPkComponents-8nGrQsC8.js";import{c as r,d as i,h as a,l as o,o as s,p as c,s as l}from"./directive-C0vuPHAp.js";import{m as u}from"./animate-with-class-CjTZI0NU-DLUnyvJU.js";import{b as d,c as f,f as p,g as m,h,l as g,o as _,s as v,v as y,x as b,y as x}from"./icons-k1pvx6yX-DU4GnyY0.js";var S=customElements;if(!S.__pkSafeDefine){let e=S.define.bind(S);S.define=((t,n,r)=>{S.get(t)||e(t,n,r)}),S.__pkSafeDefine=!0}var C=class extends l{constructor(...e){super(...e),this.icon=``,this.name=``,this.unsubscribeRegistry=null}static{this.styles=a`
        :host {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: none;
            /* Square em box + slight baseline nudge for inline text. Flex
             * parents (e.g. button slots) should zero vertical-align. */
            width: 1em;
            height: 1em;
            line-height: 1;
            vertical-align: -0.125em;
        }

        svg {
            display: block;
            width: 100%;
            height: 100%;
            fill: currentColor;
            /* Allow intentional path overhang past the icon canvas. */
            overflow: visible;
        }
    `}connectedCallback(){super.connectedCallback(),this.unsubscribeRegistry=g(()=>{this.requestUpdate()})}disconnectedCallback(){this.unsubscribeRegistry?.(),this.unsubscribeRegistry=null,super.disconnectedCallback()}render(){let e=v(this.icon||this.name);return e?c`${u(_(e,{title:this.label}))}`:i}};r([s()],C.prototype,`icon`,void 0),r([s()],C.prototype,`name`,void 0),r([s()],C.prototype,`label`,void 0),C=r([o(`pk-icon`)],C),f({check:p,ellipsis:h,gear:m,plus:y,table:x,trash:d,xmark:b});var w=[e,t,C],T=!1;async function E(){if(!T){for(let e of w)if(typeof e!=`function`)throw Error(`Table Maker Plugin Kit constructor missing from bundle`);await Promise.all(n.map(e=>customElements.whenDefined(e))),T=!0}}await E();
//# sourceMappingURL=pluginKit-AzodPx2_.js.map